<?php

declare(strict_types=1);

namespace Domain\BusinessFinance\Services;

use Carbon\CarbonImmutable;
use Domain\Audit\Contracts\AuditSink;
use Domain\BusinessFinance\FinanceBusy;
use Domain\BusinessFinance\InvalidFinanceInput;
use Domain\Errors\IdempotencyConflictException;
use Domain\Errors\ResourceNotFoundException;
use Domain\Errors\StateConflictException;
use Domain\Identity\ValueObjects\SandboxPrincipal;
use Domain\Transactions\Contracts\IdempotencyStore;
use Domain\Transactions\Enums\IdempotencyStatus;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\Uid\Uuid;

final class QuotationRecipientService
{
    public function __construct(private readonly BusinessFinanceService $finance, private readonly IdempotencyStore $idempotency, private readonly AuditSink $audit) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function manage(SandboxPrincipal $p, string $business, string $id, bool $revoke, array $input, string $key, ?string $requestId = null): array
    {
        $p = new SandboxPrincipal($p->subjectKind, strtolower($p->subjectId), strtolower($p->tenantId));
        $business = strtolower($business);
        $id = strtolower($id);

        return $this->finance->authorized($p, $business, 'documents.share', function () use ($p, $business, $id, $revoke, $input, $key, $requestId): array {
            if (! Str::isUuid($id)) {
                throw new ResourceNotFoundException('Quotation not found.');
            }
            $rules = ['expected_version' => 'required|integer|min:0|max:2147483646', 'revision' => 'required|integer|min:1|max:2147483646'];
            $rules += $revoke ? ['share_id' => 'required|uuid'] : ['expires_at' => 'required|date_format:Y-m-d\TH:i:s\Z'];
            if (! is_int($input['expected_version'] ?? null) || ! is_int($input['revision'] ?? null)
                || array_diff(array_keys($input), array_keys($rules)) !== [] || Validator::make($input, $rules)->fails()
                || ! preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', $key)) {
                throw new InvalidFinanceInput('Invalid quotation share input.');
            }
            $quote = DB::table('bf_quotes')->where('id', $id)->where('business_id', $business)->where('tenant_id', $p->tenantId)->lockForUpdate()->first();
            if ($quote === null) {
                throw new ResourceNotFoundException('Quotation not found.');
            }
            $canonical = $input;
            ksort($canonical);
            $fingerprint = hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));
            $scope = 'bf2b-share:'.hash('sha256', implode(':', [$p->tenantId, $business, $p->subjectId, $id, $revoke ? 'revoke' : 'create']));
            $claim = $this->idempotency->claim($scope, $key, $fingerprint);
            if (! hash_equals($claim->fingerprint, $fingerprint)) {
                throw new IdempotencyConflictException('Idempotency key was used for different inputs.');
            }
            if ($claim->status === IdempotencyStatus::FINAL) {
                return $claim->response_body ?? throw new StateConflictException('Final response unavailable.');
            }
            if ((int) $quote->version !== $input['expected_version']) {
                throw new StateConflictException('Quotation version changed.');
            }
            if ($revoke) {
                $share = DB::table('bf_quote_shares')->where('id', strtolower($input['share_id']))->where('quote_id', $id)->where('revision', $input['revision'])->first();
                if ($share === null) {
                    throw new ResourceNotFoundException('Share not found.');
                }
                DB::table('bf_quote_shares')->where('id', $share->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
                $response = ['share_id' => $share->id, 'revision' => (int) $share->revision, 'revoked' => true, 'token_available' => false];
            } else {
                $revision = DB::table('bf_quote_revisions')->where('quote_id', $id)->where('revision', $quote->current_revision)->firstOrFail();
                if ($quote->state !== 'ISSUED' || (int) $quote->current_revision !== $input['revision'] || $revision->snapshot === null
                    || DB::table('bf_quote_decisions')->where('quote_id', $id)->where('revision', $input['revision'])->exists()) {
                    throw new StateConflictException('Only the current undecided issued revision can be shared.');
                }
                $snapshot = json_decode((string) $revision->snapshot, true, 512, JSON_THROW_ON_ERROR);
                $recipient = $snapshot['buyer']['profile'];
                if (Validator::make($recipient, ['name' => 'required|string|max:160', 'email' => 'required|email:rfc|max:254'])->fails()) {
                    throw new InvalidFinanceInput('Issued buyer name and email are required for recipient binding.');
                }
                $expires = CarbonImmutable::parse($input['expires_at']);
                if ($expires->lessThanOrEqualTo(now()) || $expires->greaterThan(now()->addDays(7)) || $input['expires_at'] > $snapshot['valid_until']) {
                    throw new InvalidFinanceInput('Share expiry must be future, within seven days and within quotation validity.');
                }
                DB::table('bf_quote_shares')->where('quote_id', $id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
                $raw = bin2hex(random_bytes(32));
                $shareId = Uuid::v7()->toRfc4122();
                DB::table('bf_quote_shares')->insert(['id' => $shareId, 'quote_id' => $id, 'business_id' => $business, 'tenant_id' => $p->tenantId,
                    'revision' => $input['revision'], 'created_by' => $p->subjectId, 'token_hash' => hash('sha256', $raw), 'recipient_name' => $recipient['name'],
                    'recipient_email' => $recipient['email'], 'expires_at' => $expires]);
                $response = ['share_id' => $shareId, 'revision' => $input['revision'], 'revoked' => false, 'expires_at' => $input['expires_at'], 'token_available' => false];
            }
            $this->audit->append('business_finance.quote.share.'.($revoke ? 'revoke' : 'create'), 'CUSTOMER', $p->subjectId, 'QUOTATION', $id,
                $requestId, 'SUCCESS', ['share_id' => $response['share_id'], 'revision' => $response['revision']]);
            // Persist metadata only. Lost first response requires explicit replacement with a NEW key.
            $this->idempotency->finalize($claim, $revoke ? 200 : 201, $response, null);

            return isset($raw) ? [...$response, 'token_available' => true, 'token' => $raw] : $response;
        });
    }

    /**
     * Public capability entrypoint. Never accepts a dashboard principal or customer assertion of payment.
     *
     * @param  array<string, mixed>|null  $decision
     * @return array<string, mixed>
     */
    public function recipient(string $token, ?array $decision = null, string $key = '', ?string $requestId = null): array
    {
        $this->available();
        if (! preg_match('/^[a-f0-9]{64}$/D', $token)) {
            throw new ResourceNotFoundException('Quotation unavailable.');
        }
        try {
            return DB::transaction(function () use ($token, $decision, $key, $requestId): array {
                $previous = DB::selectOne("SELECT current_setting('lock_timeout') AS value");
                DB::statement("SET LOCAL lock_timeout = '3s'");
                $share = DB::table('bf_quote_shares')->where('token_hash', hash('sha256', $token))->first();
                if ($share === null) {
                    throw new ResourceNotFoundException('Quotation unavailable.');
                }
                // Same quote row as issue/revise/cancel/manage. Lock before evaluating capability eligibility.
                $quote = DB::table('bf_quotes')->where('id', $share->quote_id)->lockForUpdate()->firstOrFail();
                $share = DB::table('bf_quote_shares')->where('id', $share->id)->firstOrFail();
                $this->businessActive($share);
                $revision = DB::table('bf_quote_revisions')->where('quote_id', $quote->id)->where('revision', $share->revision)->firstOrFail();
                $snapshot = $revision->snapshot === null ? null : json_decode((string) $revision->snapshot, true, 512, JSON_THROW_ON_ERROR);
                if ($share->revoked_at !== null || CarbonImmutable::parse($share->expires_at)->lessThanOrEqualTo(now())
                    || $quote->state !== 'ISSUED' || (int) $quote->current_revision !== (int) $share->revision
                    || $snapshot === null || $snapshot['valid_until'] <= now()->utc()->format('Y-m-d\TH:i:s\Z')) {
                    throw new ResourceNotFoundException('Quotation unavailable.');
                }
                $existing = DB::table('bf_quote_decisions')->where('quote_id', $quote->id)->where('revision', $share->revision)->first();
                if ($decision !== null) {
                    if (array_diff(array_keys($decision), ['revision', 'decision', 'acknowledged']) !== []
                        || ! is_int($decision['revision'] ?? null) || $decision['revision'] !== (int) $share->revision
                        || ! in_array($decision['decision'] ?? null, ['ACCEPTED', 'REJECTED'], true) || ($decision['acknowledged'] ?? null) !== true
                        || ! preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', $key)) {
                        throw new InvalidFinanceInput('Exact revision, decision, acknowledgement and Idempotency-Key required.');
                    }
                    $fingerprint = hash('sha256', json_encode([$decision['revision'], $decision['decision'], true], JSON_THROW_ON_ERROR));
                    $keyHash = hash('sha256', $key);
                    if ($existing !== null) {
                        if ($existing->share_id === $share->id && hash_equals((string) $existing->key_hash, $keyHash)) {
                            if (! hash_equals((string) $existing->fingerprint, $fingerprint)) {
                                throw new IdempotencyConflictException('Idempotency key was used for different inputs.');
                            }
                        } else {
                            throw new StateConflictException('This revision already has a decision.');
                        }
                    } else {
                        if ((int) $quote->version >= 2147483647) {
                            throw new StateConflictException('Quotation version exhausted.');
                        }
                        DB::table('bf_quotes')->where('id', $quote->id)->update(['version' => (int) $quote->version + 1]);
                        DB::table('bf_quote_decisions')->insert(['quote_id' => $quote->id, 'revision' => $share->revision, 'share_id' => $share->id,
                            'decision' => $decision['decision'], 'fingerprint' => $fingerprint, 'key_hash' => $keyHash,
                            'recipient_name' => $share->recipient_name, 'recipient_email' => $share->recipient_email]);
                        $this->audit->append('business_finance.quote.decision', 'RECIPIENT', $share->id, 'QUOTATION', $quote->id, $requestId, 'SUCCESS',
                            ['revision' => (int) $share->revision, 'decision' => $decision['decision']]);
                        $existing = DB::table('bf_quote_decisions')->where('quote_id', $quote->id)->where('revision', $share->revision)->firstOrFail();
                    }
                }
                $this->audit->append('business_finance.quote.recipient_view', 'RECIPIENT', $share->id, 'QUOTATION', $quote->id, $requestId, 'SUCCESS',
                    ['revision' => (int) $share->revision]);
                DB::selectOne("SELECT set_config('lock_timeout', ?, true)", [(string) $previous?->value]);

                // Explicit allowlist: no contact address/email/phone, tenant IDs, tax IDs or payment instructions.
                return ['number' => $snapshot['number'], 'revision' => (int) $share->revision, 'valid_until' => $snapshot['valid_until'],
                    'seller_name' => $snapshot['seller']['profile']['display_name'], 'buyer_name' => $share->recipient_name,
                    'terms' => $snapshot['terms'], 'lines' => $snapshot['lines'], 'calculation' => $snapshot['calculation'],
                    'decision' => $existing?->decision, 'decided_at' => $existing === null ? null : CarbonImmutable::parse($existing->decided_at)->utc()->format('Y-m-d\TH:i:s\Z')];
            });
        } catch (QueryException $e) {
            if (in_array($e->errorInfo[0] ?? null, ['55P03', '40P01', '40001'], true)) {
                throw new FinanceBusy('Quotation is busy; retry with the same key.');
            }
            throw $e;
        }
    }

    private function businessActive(\stdClass $share): void
    {
        $row = DB::selectOne('SELECT CASE WHEN public.bf_lock_business(?::uuid, ?::uuid, ?::uuid, ?) THEN 1 ELSE 0 END AS allowed', [$share->tenant_id, $share->created_by, $share->business_id, 'documents.share']);
        if ($row === null || (int) $row->allowed !== 1) {
            throw new ResourceNotFoundException('Quotation unavailable.');
        }
    }

    public function available(): void
    {
        if (config('business_finance.recipient_access_enabled') !== true || ! app()->environment(['local', 'testing'])) {
            throw new ResourceNotFoundException('Quotation unavailable.');
        }
    }
}
