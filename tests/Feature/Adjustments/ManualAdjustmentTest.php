<?php

declare(strict_types=1);

namespace Tests\Feature\Adjustments;

use Database\Seeders\AdjustmentTemplateSeeder;
use Database\Seeders\ChartOfAccountsSeeder;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\LegalEntitySeeder;
use Database\Seeders\StaffRoleSeeder;
use Domain\Adjustments\Models\AdjustmentTemplate;
use Domain\Adjustments\Services\ExecuteAdjustmentCase;
use Domain\Adjustments\Services\ProposeAdjustment;
use Domain\Governance\Contracts\FlagSource;
use Domain\Identity\Models\LegalEntity;
use Domain\Ledger\Models\Journal;
use Domain\Staff\Enums\MakerCheckerExecutionState;
use Domain\Staff\Exceptions\CaseStateConflictException;
use Domain\Staff\Models\MakerCheckerCase;
use Domain\Staff\Models\StaffGrant;
use Domain\Staff\Models\StaffUser;
use Domain\Staff\Services\MakerCheckerService;
use Domain\Staff\ValueObjects\StaffPrincipal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;
use Tests\Support\FakeFlagSource;
use Tests\TestCase;

final class ManualAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    private LegalEntity $le;

    private string $tenant = '11111111-1111-7000-8000-000000000001';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CurrencySeeder::class);
        $this->seed(LegalEntitySeeder::class);
        $this->seed(ChartOfAccountsSeeder::class);
        $this->seed(StaffRoleSeeder::class);
        $this->seed(AdjustmentTemplateSeeder::class);

        $this->le = LegalEntity::query()->firstOrFail();
    }

    private function makeStaff(string $name): StaffUser
    {
        return StaffUser::create([
            'id' => Uuid::v7()->toRfc4122(),
            'display_name' => $name,
            'email_ref' => strtolower($name).'@example.test',
            'status' => 'ACTIVE',
        ]);
    }

    private function grant(string $staffId, string $role): void
    {
        StaffGrant::create([
            'id' => Uuid::v7()->toRfc4122(),
            'staff_user_id' => $staffId,
            'role_code' => $role,
            'tenant_id' => $this->tenant,
            'legal_entity_id' => $this->le->id,
            'granted_at' => now(),
        ]);
    }

    private function principal(StaffUser $staff): StaffPrincipal
    {
        return new StaffPrincipal($staff->id, 'cred-'.Uuid::v7());
    }

    private function approve(StaffUser $checker, string $caseId): void
    {
        $case = MakerCheckerCase::query()->findOrFail($caseId);

        app(MakerCheckerService::class)->approve(
            principal: $this->principal($checker),
            caseId: $case->id,
            reason: 'reviewed',
            expectedVersion: $case->version,
        );
    }

    public function test_happy_path_posts_adjustment_with_reference(): void
    {
        $maker = $this->makeStaff('Maker');
        $checker = $this->makeStaff('Checker');
        $this->grant($maker->id, 'FINANCE_CONTROLLER');
        $this->grant($checker->id, 'OPERATIONS_APPROVER');

        $template = AdjustmentTemplate::query()->where('code', 'OP_CORR_CASH_TO_SUSPENSE')->firstOrFail();

        $case = app(ProposeAdjustment::class)->propose(
            principal: $this->principal($maker),
            tenantId: $this->tenant,
            templateId: $template->id,
            legalEntityId: $this->le->id,
            currency: 'KES',
            amountMinor: 5_000,
            reasonCode: 'OPERATOR_CORRECTION',
            reasonText: 'Cash counted higher than ledger.',
            evidenceUri: 'file://evidence/cash-count-1.pdf',
            caseReference: 'OPS-2026-001',
        );

        $this->approve($checker, $case->id);

        $execution = app(ExecuteAdjustmentCase::class)->execute(
            principal: $this->principal($checker),
            caseId: $case->id,
            idempotencyKey: 'adj-1',
        );

        $this->assertSame(MakerCheckerExecutionState::SUCCEEDED, $execution->state);

        $journalId = $execution->result['journal_id'] ?? null;
        $this->assertNotNull($journalId);

        /** @var object{reference_kind: string|null, reference_id: string|null}|null $reference */
        $reference = DB::table('journals')->where('id', $journalId)->first();
        $this->assertNotNull($reference);
        $this->assertSame('maker_checker_case', $reference->reference_kind);
        $this->assertSame($case->id, $reference->reference_id);

        $this->assertSame(1, Journal::query()->where('posting_kind', 'PT-15')->count());
    }

    public function test_proposer_cannot_approve(): void
    {
        $staff = $this->makeStaff('Solo');
        $this->grant($staff->id, 'FINANCE_CONTROLLER');

        $template = AdjustmentTemplate::query()->where('code', 'OP_CORR_CASH_TO_SUSPENSE')->firstOrFail();

        $case = app(ProposeAdjustment::class)->propose(
            principal: $this->principal($staff),
            tenantId: $this->tenant,
            templateId: $template->id,
            legalEntityId: $this->le->id,
            currency: 'KES',
            amountMinor: 5_000,
            reasonCode: 'OPERATOR_CORRECTION',
            reasonText: 'test',
            evidenceUri: 'file://evidence/1.pdf',
            caseReference: 'OPS-1',
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Authorization denied: SELF_APPROVAL_FORBIDDEN');

        $this->approve($staff, $case->id);
    }

    public function test_reason_code_not_permitted_is_rejected_at_propose(): void
    {
        $maker = $this->makeStaff('Maker');
        $this->grant($maker->id, 'FINANCE_CONTROLLER');

        $template = AdjustmentTemplate::query()->where('code', 'OP_CORR_CASH_TO_SUSPENSE')->firstOrFail();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Reason code CUSTOMER_REMEDIATION is not permitted by this template.');

        app(ProposeAdjustment::class)->propose(
            principal: $this->principal($maker),
            tenantId: $this->tenant,
            templateId: $template->id,
            legalEntityId: $this->le->id,
            currency: 'KES',
            amountMinor: 5_000,
            reasonCode: 'CUSTOMER_REMEDIATION',
            reasonText: 'test',
            evidenceUri: 'file://evidence/1.pdf',
            caseReference: 'OPS-1',
        );
    }

    public function test_template_out_of_scope_is_rejected_at_propose(): void
    {
        $maker = $this->makeStaff('Maker');
        $this->grant($maker->id, 'FINANCE_CONTROLLER');

        $template = AdjustmentTemplate::query()->where('code', 'OP_CORR_CASH_TO_SUSPENSE')->firstOrFail();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Template does not apply to this legal entity or currency.');

        app(ProposeAdjustment::class)->propose(
            principal: $this->principal($maker),
            tenantId: $this->tenant,
            templateId: $template->id,
            legalEntityId: $this->le->id,
            currency: 'USD',
            amountMinor: 5_000,
            reasonCode: 'OPERATOR_CORRECTION',
            reasonText: 'test',
            evidenceUri: 'file://evidence/1.pdf',
            caseReference: 'OPS-1',
        );
    }

    public function test_tampered_payload_is_rejected_at_execution(): void
    {
        $maker = $this->makeStaff('Maker');
        $checker = $this->makeStaff('Checker');
        $this->grant($maker->id, 'FINANCE_CONTROLLER');
        $this->grant($checker->id, 'OPERATIONS_APPROVER');

        $template = AdjustmentTemplate::query()->where('code', 'OP_CORR_CASH_TO_SUSPENSE')->firstOrFail();

        $case = app(ProposeAdjustment::class)->propose(
            principal: $this->principal($maker),
            tenantId: $this->tenant,
            templateId: $template->id,
            legalEntityId: $this->le->id,
            currency: 'KES',
            amountMinor: 5_000,
            reasonCode: 'OPERATOR_CORRECTION',
            reasonText: 'test',
            evidenceUri: 'file://evidence/1.pdf',
            caseReference: 'OPS-1',
        );

        $this->approve($checker, $case->id);

        MakerCheckerCase::query()->whereKey($case->id)->update([
            'payload' => json_encode([
                'template_id' => $template->id,
                'legal_entity_id' => $this->le->id,
                'currency' => 'KES',
                'amount_minor' => 999_999,
                'reason_code' => 'OPERATOR_CORRECTION',
                'reason_text' => 'tampered',
                'evidence_uri' => 'file://evidence/1.pdf',
                'case_reference' => 'OPS-1',
            ]),
        ]);

        $this->expectException(CaseStateConflictException::class);
        $this->expectExceptionMessage('Case payload has changed since approval.');

        app(ExecuteAdjustmentCase::class)->execute(
            principal: $this->principal($checker),
            caseId: $case->id,
            idempotencyKey: 'adj-tampered',
        );
    }

    public function test_duplicate_execution_does_not_post_twice(): void
    {
        $maker = $this->makeStaff('Maker');
        $checker = $this->makeStaff('Checker');
        $this->grant($maker->id, 'FINANCE_CONTROLLER');
        $this->grant($checker->id, 'OPERATIONS_APPROVER');

        $template = AdjustmentTemplate::query()->where('code', 'OP_CORR_CASH_TO_SUSPENSE')->firstOrFail();

        $case = app(ProposeAdjustment::class)->propose(
            principal: $this->principal($maker),
            tenantId: $this->tenant,
            templateId: $template->id,
            legalEntityId: $this->le->id,
            currency: 'KES',
            amountMinor: 5_000,
            reasonCode: 'OPERATOR_CORRECTION',
            reasonText: 'test',
            evidenceUri: 'file://evidence/1.pdf',
            caseReference: 'OPS-1',
        );

        $this->approve($checker, $case->id);

        $flags = new FakeFlagSource;
        $flags->setFresh(true);
        $this->app->instance(FlagSource::class, $flags);
        $service = app(ExecuteAdjustmentCase::class);
        $first = $service->execute($this->principal($checker), $case->id, 'adj-key-1');
        $flags->setFresh(false);
        $second = $service->execute($this->principal($checker), $case->id, 'adj-key-1');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Journal::query()->where('posting_kind', 'PT-15')->count());
    }

    public function test_rejected_case_cannot_execute(): void
    {
        $maker = $this->makeStaff('Maker');
        $checker = $this->makeStaff('Checker');
        $this->grant($maker->id, 'FINANCE_CONTROLLER');
        $this->grant($checker->id, 'OPERATIONS_APPROVER');

        $template = AdjustmentTemplate::query()->where('code', 'OP_CORR_CASH_TO_SUSPENSE')->firstOrFail();

        $case = app(ProposeAdjustment::class)->propose(
            principal: $this->principal($maker),
            tenantId: $this->tenant,
            templateId: $template->id,
            legalEntityId: $this->le->id,
            currency: 'KES',
            amountMinor: 5_000,
            reasonCode: 'OPERATOR_CORRECTION',
            reasonText: 'test',
            evidenceUri: 'file://evidence/1.pdf',
            caseReference: 'OPS-1',
        );

        app(MakerCheckerService::class)->reject(
            principal: $this->principal($checker),
            caseId: $case->id,
            reason: 'insufficient evidence',
            expectedVersion: $case->version,
        );

        $this->expectException(CaseStateConflictException::class);
        $this->expectExceptionMessage('Case is not in PROPOSED state (currently REJECTED).');

        app(ExecuteAdjustmentCase::class)->execute(
            principal: $this->principal($checker),
            caseId: $case->id,
            idempotencyKey: 'adj-rejected',
        );
    }
}
