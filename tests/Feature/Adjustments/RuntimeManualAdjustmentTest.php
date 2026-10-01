<?php

declare(strict_types=1);

namespace Tests\Feature\Adjustments;

use Database\Seeders\AdjustmentTemplateSeeder;
use Database\Seeders\ChartOfAccountsSeeder;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\LegalEntitySeeder;
use Database\Seeders\StaffRoleSeeder;
use Domain\Accounts\Enums\Side;
use Domain\Accounts\Models\Account;
use Domain\Adjustments\Models\AdjustmentTemplate;
use Domain\Adjustments\Services\ExecuteAdjustmentCase;
use Domain\Adjustments\Services\ProposeAdjustment;
use Domain\Governance\Contracts\FlagSource;
use Domain\Identity\Models\LegalEntity;
use Domain\Ledger\Contracts\PostingGateway;
use Domain\Ledger\DTO\JournalDraft;
use Domain\Ledger\DTO\JournalDraftLine;
use Domain\Staff\Enums\MakerCheckerExecutionState;
use Domain\Staff\Exceptions\CaseStateConflictException;
use Domain\Staff\Models\MakerCheckerCase;
use Domain\Staff\Models\MakerCheckerExecution;
use Domain\Staff\Models\StaffGrant;
use Domain\Staff\Models\StaffUser;
use Domain\Staff\Services\MakerCheckerService;
use Domain\Staff\ValueObjects\StaffPrincipal;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;
use Tests\Support\FakeFlagSource;
use Tests\TestCase;

final class RuntimeManualAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    private string $tenant = '11111111-1111-7000-8000-000000000001';

    private LegalEntity $le;

    private StaffUser $maker;

    private StaffUser $checker;

    private AdjustmentTemplate $template;

    private Account $debit;

    private Account $credit;

    private FakeFlagSource $flags;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CurrencySeeder::class);
        $this->seed(LegalEntitySeeder::class);
        $this->seed(ChartOfAccountsSeeder::class);
        $this->seed(StaffRoleSeeder::class);
        $this->seed(AdjustmentTemplateSeeder::class);
        $this->le = LegalEntity::query()->firstOrFail();
        $this->template = AdjustmentTemplate::query()->where('code', 'OP_CORR_CASH_TO_SUSPENSE')->firstOrFail();
        $this->debit = Account::query()->where('code', '1000')->firstOrFail();
        $this->credit = Account::query()->where('code', '2200')->firstOrFail();
        $this->maker = $this->staff('Maker', 'FINANCE_CONTROLLER');
        $this->checker = $this->staff('Checker', 'OPERATIONS_APPROVER');
        $this->flags = new FakeFlagSource;
        $this->flags->setFresh(true);
        $this->app->instance(FlagSource::class, $this->flags);
        DB::unprepared((string) file_get_contents(base_path('database/grants/furaia_app.sql')));
        $this->asRuntime(static fn (): int => 0);
    }

    private function staff(string $name, string $role): StaffUser
    {
        $staff = StaffUser::query()->create([
            'display_name' => $name, 'email_ref' => $name.'@example.test', 'status' => 'ACTIVE',
        ]);
        StaffGrant::query()->create([
            'staff_user_id' => $staff->id, 'role_code' => $role,
            'tenant_id' => $this->tenant, 'legal_entity_id' => $this->le->id,
            'granted_at' => now(),
        ]);

        return $staff;
    }

    private function principal(StaffUser $staff): StaffPrincipal
    {
        return new StaffPrincipal($staff->id, 'test-credential');
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function asRuntime(callable $callback): mixed
    {
        try {
            return DB::transaction(function () use ($callback): mixed {
                DB::statement('SET LOCAL ROLE furaia_app');
                $row = DB::selectOne('SELECT current_user AS role');
                $this->assertNotNull($row);
                $this->assertSame('furaia_app', $row->role);

                return $callback();
            });
        } finally {
            DB::statement('RESET ROLE');
        }
    }

    private function approvedCase(): MakerCheckerCase
    {
        $case = $this->asRuntime(fn (): MakerCheckerCase => app(ProposeAdjustment::class)->propose(
            principal: $this->principal($this->maker), tenantId: $this->tenant,
            templateId: $this->template->id, legalEntityId: $this->le->id,
            currency: 'KES', amountMinor: 5_000, reasonCode: 'OPERATOR_CORRECTION',
            reasonText: 'Test correction', evidenceUri: 's3://test-evidence/correction',
            caseReference: 'TEST-PT15',
        ));

        return $this->asRuntime(fn (): MakerCheckerCase => app(MakerCheckerService::class)->approve(
            $this->principal($this->checker), $case->id, 'reviewed', $case->version,
        ));
    }

    private function execute(MakerCheckerCase $case, string $key = 'adjustment'): MakerCheckerExecution
    {
        return $this->asRuntime(fn (): MakerCheckerExecution => app(ExecuteAdjustmentCase::class)->execute(
            $this->principal($this->checker), $case->id, $key,
        ));
    }

    private function assertBalances(int $amount, int $version): void
    {
        foreach ([$this->debit, $this->credit] as $account) {
            $this->assertDatabaseHas('account_balances', [
                'account_id' => $account->id, 'posted_minor' => $amount,
                'reserved_minor' => 0, 'version' => $version,
            ]);
        }
    }

    public function test_runtime_posts_balanced_journal_with_reference_and_audit(): void
    {
        $case = $this->approvedCase();
        $execution = $this->execute($case);
        $this->assertSame(MakerCheckerExecutionState::SUCCEEDED, $execution->state);
        $journalId = $execution->result['journal_id'] ?? null;
        $this->assertNotNull($journalId);
        $this->assertDatabaseHas('journals', [
            'id' => $journalId, 'posting_kind' => 'PT-15', 'status' => 'POSTED',
            'reference_kind' => 'maker_checker_case', 'reference_id' => $case->id,
            'operation_id' => null,
        ]);
        $this->assertDatabaseHas('journal_lines', ['journal_id' => $journalId, 'account_id' => $this->debit->id, 'side' => 'DEBIT', 'amount_minor' => 5_000]);
        $this->assertDatabaseHas('journal_lines', ['journal_id' => $journalId, 'account_id' => $this->credit->id, 'side' => 'CREDIT', 'amount_minor' => 5_000]);
        $this->assertSame(2, DB::table('journal_lines')->where('journal_id', $journalId)->count());
        $this->assertDatabaseHas('audit_events', ['resource_id' => $case->id, 'event_type' => 'maker_checker.execution.succeeded']);
        $this->assertBalances(5_000, 1);
    }

    public function test_terminal_replay_preserves_result_while_gate_disabled(): void
    {
        $case = $this->approvedCase();
        $first = $this->execute($case);
        $this->assertSame(MakerCheckerExecutionState::SUCCEEDED, $first->state);
        $this->flags->setFresh(false);
        $second = $this->execute($case);
        $this->assertSame($first->id, $second->id);
        $a = $first->result;
        $b = $second->result;
        $this->assertNotNull($a);
        $this->assertNotNull($b);
        ksort($a);
        ksort($b);
        $this->assertSame($a, $b);
        $this->assertDatabaseCount('journals', 1);
        $this->assertSame(1, DB::table('audit_events')->where('event_type', 'maker_checker.execution.succeeded')->count());
        $this->assertBalances(5_000, 1);
    }

    public function test_disabled_gate_blocks_without_posting_and_same_key_retries(): void
    {
        $case = $this->approvedCase();
        $this->flags->setFresh(false);
        $blocked = $this->execute($case);
        $this->assertSame(MakerCheckerExecutionState::BLOCKED, $blocked->state);
        $this->assertSame('MONEY_WRITES_DISABLED', $blocked->failure_reason);
        $this->assertDatabaseCount('journals', 0);
        $this->assertBalances(0, 0);
        $this->flags->setFresh(true);
        $retry = $this->execute($case);
        $this->assertSame($blocked->id, $retry->id);
        $this->assertSame(MakerCheckerExecutionState::SUCCEEDED, $retry->state);
        $this->assertDatabaseCount('journals', 1);
        $this->assertBalances(5_000, 1);
    }

    public function test_unavailable_gate_blocks_without_posting_and_same_key_retries(): void
    {
        $case = $this->approvedCase();
        $this->flags->setUnavailable();
        $this->flags->failRefresh();
        $blocked = $this->execute($case);
        $this->assertSame(MakerCheckerExecutionState::BLOCKED, $blocked->state);
        $this->assertSame('MONEY_WRITES_GATE_UNAVAILABLE', $blocked->failure_reason);
        $this->assertDatabaseCount('journals', 0);
        $this->assertBalances(0, 0);
        $this->flags->allowRefresh();
        $this->flags->setFresh(true);
        $retry = $this->execute($case);
        $this->assertSame($blocked->id, $retry->id);
        $this->assertSame(MakerCheckerExecutionState::SUCCEEDED, $retry->state);
    }

    public function test_inactive_template_fails_without_posting(): void
    {
        $case = $this->approvedCase();
        $this->template->status = 'SUSPENDED';
        $this->template->save();
        $execution = $this->execute($case);
        $this->assertSame(MakerCheckerExecutionState::FAILED, $execution->state);
        $this->assertNotNull($execution->failure_reason);
        $this->assertDatabaseCount('journals', 0);
        $this->assertBalances(0, 0);
    }

    public function test_posting_failure_rolls_back_draft_lines_and_projections(): void
    {
        $case = $this->approvedCase();
        // Force a real post_journal bigint overflow after draft/line insertion.
        DB::table('account_balances')->where('account_id', $this->credit->id)->update(['posted_minor' => PHP_INT_MAX]);
        $execution = $this->execute($case);
        $this->assertSame(MakerCheckerExecutionState::FAILED, $execution->state);
        $this->assertNotNull($execution->failure_reason);
        $this->assertStringStartsWith('POST_FAILED:', $execution->failure_reason);
        $this->assertDatabaseCount('journals', 0);
        $this->assertDatabaseCount('journal_lines', 0);
        $this->assertDatabaseHas('account_balances', ['account_id' => $this->debit->id, 'posted_minor' => 0, 'reserved_minor' => 0, 'version' => 0]);
        $this->assertDatabaseHas('account_balances', ['account_id' => $this->credit->id, 'posted_minor' => PHP_INT_MAX, 'reserved_minor' => 0, 'version' => 0]);
    }

    public function test_tampered_payload_denies_before_execution_claim(): void
    {
        $case = $this->approvedCase();
        $payload = $case->payload;
        $payload['amount_minor'] = 10_000;
        $case->payload = $payload;
        $case->save();
        try {
            $this->execute($case);
            $this->fail('Tampered payload must be denied.');
        } catch (CaseStateConflictException $e) {
            $this->assertSame('Case payload has changed since approval.', $e->getMessage());
        }
        $this->assertDatabaseCount('maker_checker_executions', 0);
        $this->assertDatabaseCount('journals', 0);
        $this->assertBalances(0, 0);
    }

    public function test_revoked_staff_cannot_claim_adjustment_execution(): void
    {
        $case = $this->approvedCase();
        StaffGrant::query()->where('staff_user_id', $this->checker->id)->update(['revoked_at' => now()]);
        try {
            $this->execute($case);
            $this->fail('Revoked staff must be denied.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Authorization denied: NO_GRANT_IN_SCOPE', $e->getMessage());
        }
        $this->assertDatabaseCount('maker_checker_executions', 0);
        $this->assertDatabaseCount('journals', 0);
        $this->assertBalances(0, 0);
    }

    public function test_direct_posted_reference_updates_remain_denied(): void
    {
        $case = $this->approvedCase();
        $execution = $this->execute($case);
        $this->assertSame(MakerCheckerExecutionState::SUCCEEDED, $execution->state);
        $journalId = $execution->result['journal_id'] ?? null;
        $this->assertNotNull($journalId);
        foreach (['reference_kind' => 'TAMPER', 'reference_id' => Uuid::v7()->toRfc4122()] as $column => $value) {
            try {
                $this->asRuntime(fn () => DB::table('journals')->where('id', $journalId)->update([$column => $value]));
                $this->fail('Runtime journal UPDATE must be denied.');
            } catch (QueryException $e) {
                $this->assertSame('42501', $e->errorInfo[0] ?? null);
            }
        }
        $this->assertDatabaseHas('journals', ['id' => $journalId, 'reference_kind' => 'maker_checker_case', 'reference_id' => $case->id]);
    }

    public function test_outer_rollback_restores_posting_execution_and_audit(): void
    {
        $case = $this->approvedCase();
        $auditCount = DB::table('audit_events')->count();
        try {
            $this->asRuntime(function () use ($case): void {
                $execution = $this->execute($case);
                $this->assertSame(MakerCheckerExecutionState::SUCCEEDED, $execution->state);
                throw new \RuntimeException('ROLLBACK_TEST');
            });
        } catch (\RuntimeException $e) {
            $this->assertSame('ROLLBACK_TEST', $e->getMessage());
        }
        $this->assertDatabaseCount('maker_checker_executions', 0);
        $this->assertDatabaseCount('journals', 0);
        $this->assertDatabaseCount('journal_lines', 0);
        $this->assertDatabaseCount('audit_events', $auditCount);
        $this->assertBalances(0, 0);
    }

    public function test_existing_draft_callers_default_to_null_references(): void
    {
        $journal = $this->asRuntime(fn () => app(PostingGateway::class)->post(new JournalDraft(
            eventId: Uuid::v7()->toRfc4122(), legalEntityId: $this->le->id,
            currency: 'KES', postingKind: 'COMPATIBILITY', reasonCode: 'TEST',
            occurredAt: new \DateTimeImmutable('now'),
            lines: [
                new JournalDraftLine($this->debit->id, Side::DEBIT, 100, 1),
                new JournalDraftLine($this->credit->id, Side::CREDIT, 100, 2),
            ],
        )));
        $this->assertDatabaseHas('journals', ['id' => $journal->id, 'status' => 'POSTED', 'reference_kind' => null, 'reference_id' => null, 'operation_id' => null]);
    }
}
