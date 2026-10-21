<?php

declare(strict_types=1);

namespace Domain\BusinessFinance\Services;

use Carbon\CarbonImmutable;
use Domain\Audit\Contracts\AuditSink;
use Domain\BusinessFinance\InvalidFinanceInput;
use Domain\Errors\IdempotencyConflictException;
use Domain\Errors\ResourceNotFoundException;
use Domain\Errors\StateConflictException;
use Domain\Identity\ValueObjects\SandboxPrincipal;
use Domain\Transactions\Contracts\IdempotencyStore;
use Domain\Transactions\Enums\IdempotencyStatus;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\Uid\Uuid;

/** Private dashboard documents only. No recipient capability or monetary command. */
final class QuotationService
{
    public function __construct(
        private readonly BusinessFinanceService $finance,
        private readonly FinanceCalculator $calculator,
        private readonly IdempotencyStore $idempotency,
        private readonly AuditSink $audit,
    ) {}

    /** @return array<string, mixed> */
    public function read(SandboxPrincipal $principal, string $business, ?string $id = null, ?int $revision = null, int $limit = 20, ?string $cursor = null): array
    {
        $principal = $this->principal($principal);
        $business = strtolower($business);
        $id = $id === null ? null : strtolower($id);
        $cursor = $cursor === null ? null : strtolower($cursor);

        return $this->finance->authorized($principal, $business, 'finance.view', function () use ($principal, $business, $id, $revision, $limit, $cursor): array {
            if ($id !== null) {
                $this->uuid($id);
                $quote = $this->query($principal, $business)->where('id', $id)->sharedLock()->first();
                if ($quote === null) {
                    throw new ResourceNotFoundException('Quotation not found.');
                }
                if ($revision !== null && $revision < 1) {
                    throw new InvalidFinanceInput('Invalid revision.');
                }

                return $this->resource($quote, $revision);
            }
            if ($limit < 1 || $limit > 100 || ($cursor !== null && ! Str::isUuid($cursor))) {
                throw new InvalidFinanceInput('Invalid pagination.');
            }
            $query = $this->query($principal, $business)->orderBy('id');
            if ($cursor !== null) {
                $query->where('id', '>', $cursor);
            }
            $rows = $query->limit($limit + 1)->get();
            $visible = $rows->take($limit);

            // List metadata only. Fetch the exact revision with the resource endpoint.
            return ['data' => $visible->map(fn (\stdClass $q): array => $this->metadata($q))->values()->all(),
                'next_cursor' => $rows->count() > $limit ? $visible->last()?->id : null];
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function mutate(SandboxPrincipal $principal, string $business, string $action, ?string $id, array $input, string $key, ?string $requestId = null): array
    {
        $principal = $this->principal($principal);
        $business = strtolower($business);
        $id = $id === null ? null : strtolower($id);
        if (! in_array($action, ['create', 'edit', 'issue', 'revise', 'cancel'], true)) {
            throw new InvalidFinanceInput('Unsupported quotation action.');
        }
        $permission = in_array($action, ['issue', 'cancel'], true) ? 'documents.issue' : 'documents.draft';

        return $this->finance->authorized($principal, $business, $permission, function () use ($principal, $business, $action, $id, $input, $key, $requestId): array {
            if (($action === 'create') !== ($id === null) || ! preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', $key)) {
                throw new InvalidFinanceInput('Valid resource and Idempotency-Key required.');
            }
            if ($id !== null) {
                $this->uuid($id);
                // Current scope is checked before private FINAL replay; resource rows are retained.
                if (! $this->query($principal, $business)->where('id', $id)->exists()) {
                    throw new ResourceNotFoundException('Quotation not found.');
                }
            }
            $this->validate($action, $input);
            $scope = 'bf2a:'.hash('sha256', implode(':', [$principal->tenantId, $business, $principal->subjectId, $action, $id ?? '']));
            $fingerprint = hash('sha256', json_encode($this->canonical($input), JSON_THROW_ON_ERROR));
            $claim = $this->idempotency->claim($scope, $key, $fingerprint);
            if (! hash_equals($claim->fingerprint, $fingerprint)) {
                throw new IdempotencyConflictException('Idempotency key was used for different inputs.');
            }
            if ($claim->status === IdempotencyStatus::FINAL) {
                return $claim->response_body ?? throw new StateConflictException('Final response unavailable.');
            }
            $id ??= Uuid::v7()->toRfc4122();
            if ($action === 'create') {
                $this->document($principal, $business, $input);
                DB::table('bf_quotes')->insert(['id' => $id, 'business_id' => $business, 'tenant_id' => $principal->tenantId]);
                $this->insertRevision($principal, $business, $id, 1, $input);
            } else {
                $quote = $this->query($principal, $business)->where('id', $id)->lockForUpdate()->firstOrFail();
                if ((int) $quote->version !== $input['expected_version'] || $quote->state === 'CANCELLED') {
                    throw new StateConflictException('Quotation state or version changed.');
                }
                if (DB::table('bf_quote_decisions')->where('quote_id', $id)->where('revision', $quote->current_revision)->exists()) {
                    throw new StateConflictException('A decided quotation cannot be revised or cancelled.');
                }
                $revision = DB::table('bf_quote_revisions')->where('quote_id', $id)->where('revision', $quote->current_revision)->lockForUpdate()->firstOrFail();
                $changes = ['version' => (int) $quote->version + 1];
                if ($action === 'edit') {
                    if ($quote->state !== 'DRAFT') {
                        throw new StateConflictException('Issued content requires a new revision.');
                    }
                    $content = $input;
                    unset($content['expected_version']);
                    $this->document($principal, $business, $content);
                    DB::table('bf_quote_revisions')->where('quote_id', $id)->where('revision', $quote->current_revision)
                        ->update(['content' => json_encode($content, JSON_THROW_ON_ERROR)]);
                } elseif ($action === 'issue') {
                    if ($quote->state !== 'DRAFT' || $revision->issued_at !== null) {
                        throw new StateConflictException('Only a draft can be issued.');
                    }
                    $snapshot = $this->document($principal, $business, $this->decode($revision->content));
                    if ($snapshot['valid_until'] <= now()->utc()->format('Y-m-d\TH:i:s\Z')) {
                        throw new StateConflictException('Quotation validity has elapsed.');
                    }
                    $number = $quote->number;
                    if ($number === null) {
                        $number = DB::selectOne('SELECT public.bf_next_quote_number(?::uuid, ?::uuid, ?::uuid) AS number', [$principal->tenantId, $principal->subjectId, $business])?->number;
                    }
                    $snapshot['number'] = 'Q-'.str_pad((string) $number, 6, '0', STR_PAD_LEFT);
                    $snapshot['revision'] = (int) $quote->current_revision;
                    DB::table('bf_quote_revisions')->where('quote_id', $id)->where('revision', $quote->current_revision)
                        ->update(['snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'issued_at' => now()]);
                    $changes += ['state' => 'ISSUED', 'number' => $number];
                } elseif ($action === 'revise') {
                    if ($quote->state !== 'ISSUED' || (int) $quote->current_revision >= 2147483646) {
                        throw new StateConflictException('Only an issued quotation can be revised.');
                    }
                    $next = (int) $quote->current_revision + 1;
                    $this->insertRevision($principal, $business, $id, $next, $this->decode($revision->content));
                    $changes += ['state' => 'DRAFT', 'current_revision' => $next];
                } else {
                    $changes += ['state' => 'CANCELLED', 'cancel_reason' => $input['reason']];
                }
                $this->query($principal, $business)->where('id', $id)->update($changes);
            }
            $response = $this->resource($this->query($principal, $business)->where('id', $id)->firstOrFail());
            $this->audit->append('business_finance.quote.'.$action, 'CUSTOMER', $principal->subjectId, 'QUOTATION', $id, $requestId, 'SUCCESS',
                ['business_id' => $business, 'version' => $response['version'], 'revision' => $response['current_revision']]);
            $this->idempotency->finalize($claim, $action === 'create' ? 201 : 200, $response, null);

            return $response;
        });
    }

    /**
     * Re-resolve current settings/contact/currency under locks before freezing an issue.
     *
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    private function document(SandboxPrincipal $principal, string $business, array $content): array
    {
        $contact = DB::table('bf_contacts')->where('id', strtolower((string) $content['contact_id']))
            ->where('business_id', $business)->where('tenant_id', $principal->tenantId)->whereNull('archived_at')->sharedLock()->first();
        if ($contact === null) {
            throw new ResourceNotFoundException('Active business contact not found.');
        }
        $settings = DB::table('bf_settings')->where('business_id', $business)->where('tenant_id', $principal->tenantId)->sharedLock()->first();
        $seller = ['calculation_rule_version' => FinanceCalculator::RULE,
            ...($settings === null ? [] : $this->decode($settings->content))];
        if (empty($seller['display_name'])) {
            throw new InvalidFinanceInput('Configure seller display_name before drafting.');
        }
        // Runtime has no UPDATE privilege on currencies; the bounded definer only locks a current enabled row.
        $currency = DB::selectOne('SELECT public.bf_quote_currency(?::uuid, ?::uuid, ?::uuid, ?) AS exponent',
            [$principal->tenantId, $principal->subjectId, $business, $content['currency']]);
        if ($currency === null || $currency->exponent === null) {
            throw new InvalidFinanceInput('Unsupported currency.');
        }
        $taxes = [];
        foreach ($seller['tax_rules'] ?? [] as $tax) {
            $taxes[$tax['id']] = $tax;
        }
        $lines = [];
        $calculation = [];
        foreach ($content['lines'] as $line) {
            $tax = null;
            if (isset($line['tax_rule_id'])) {
                $tax = $taxes[$line['tax_rule_id']] ?? throw new InvalidFinanceInput('Unknown configured tax rule.');
            }
            $calculation[] = ['quantity' => $line['quantity'], 'unit_minor' => $line['unit_minor'],
                'discount_percent' => $line['discount_percent'] ?? '0', 'tax_percent' => $tax['rate_percent'] ?? '0'];
            $lines[] = [...$line, 'tax_rule' => $tax];
        }
        // The registry identity and editable branding have different meanings.
        $registry = DB::table('bf_businesses')->where('id', $business)->firstOrFail();

        return ['seller' => ['business_id' => $business, 'legal_entity_id' => $registry->legal_entity_id, 'profile' => $seller],
            'buyer' => ['contact_id' => $contact->id, 'profile' => $this->decode($contact->content)],
            'currency' => $content['currency'], 'valid_until' => $content['valid_until'], 'terms' => $content['terms'] ?? '',
            'lines' => $lines, 'calculation' => $this->calculator->calculate($content['currency'], (int) $currency->exponent, $calculation)];
    }

    /** @param array<string, mixed> $input */
    private function validate(string $action, array $input): void
    {
        $rules = $action === 'create' ? [] : ['expected_version' => 'required|integer|min:0|max:2147483646'];
        if ($action !== 'create' && ! is_int($input['expected_version'] ?? null)) {
            throw new InvalidFinanceInput('Integer expected_version required.');
        }
        if (in_array($action, ['create', 'edit'], true)) {
            $rules += ['contact_id' => 'required|uuid', 'currency' => 'required|string|size:3',
                'valid_until' => 'required|date_format:Y-m-d\TH:i:s\Z', 'terms' => 'sometimes|string|max:4000',
                'lines' => 'required|array|list|min:1|max:100',
                'lines.*' => 'required|array:description,quantity,unit_minor,discount_percent,tax_rule_id',
                'lines.*.description' => 'required|string|max:500', 'lines.*.quantity' => 'required|string|max:16',
                'lines.*.unit_minor' => 'required|string|max:12', 'lines.*.discount_percent' => 'sometimes|string|max:16',
                'lines.*.tax_rule_id' => 'sometimes|nullable|string|regex:/^[A-Z][A-Z0-9_]{0,31}$/D'];
        } elseif ($action === 'cancel') {
            $rules += ['reason' => 'required|string|max:500'];
        }
        $keys = array_filter(array_keys($rules), static fn (string $key): bool => ! str_contains($key, '.'));
        if (array_diff(array_keys($input), $keys) !== [] || Validator::make($input, $rules)->fails()) {
            throw new InvalidFinanceInput('Invalid quotation input.');
        }
    }

    /** @return array<string, mixed> */
    private function metadata(\stdClass $q): array
    {
        return ['id' => $q->id, 'business_id' => $q->business_id, 'state' => $q->state, 'current_revision' => (int) $q->current_revision,
            'version' => (int) $q->version, 'number' => $q->number === null ? null : 'Q-'.str_pad((string) $q->number, 6, '0', STR_PAD_LEFT),
            'cancel_reason' => $q->cancel_reason,
            'decision' => DB::table('bf_quote_decisions')->where('quote_id', $q->id)->where('revision', $q->current_revision)->value('decision')];
    }

    /** @return array<string, mixed> */
    private function resource(\stdClass $q, ?int $revision = null): array
    {
        $revision ??= (int) $q->current_revision;
        $r = DB::table('bf_quote_revisions')->where('quote_id', $q->id)->where('revision', $revision)->first();
        if ($r === null) {
            throw new ResourceNotFoundException('Quotation revision not found.');
        }

        return [...$this->metadata($q), 'revision' => $revision, 'content' => $this->decode($r->content),
            'snapshot' => $r->snapshot === null ? null : $this->decode($r->snapshot),
            'issued_at' => $r->issued_at === null ? null : CarbonImmutable::parse($r->issued_at)->utc()->format('Y-m-d\TH:i:s\Z'),
            'expired' => $r->issued_at !== null && $this->decode($r->content)['valid_until'] <= now()->utc()->format('Y-m-d\TH:i:s\Z')];
    }

    private function query(SandboxPrincipal $principal, string $business): Builder
    {
        return DB::table('bf_quotes')->where('business_id', $business)->where('tenant_id', $principal->tenantId);
    }

    /** @param array<string, mixed> $content */
    private function insertRevision(SandboxPrincipal $principal, string $business, string $id, int $revision, array $content): void
    {
        DB::table('bf_quote_revisions')->insert(['quote_id' => $id, 'business_id' => $business, 'tenant_id' => $principal->tenantId,
            'revision' => $revision, 'content' => json_encode($content, JSON_THROW_ON_ERROR)]);
    }

    /** @return array<string, mixed> */
    private function decode(string $json): array
    {
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    private function principal(SandboxPrincipal $p): SandboxPrincipal
    {
        return new SandboxPrincipal($p->subjectKind, strtolower($p->subjectId), strtolower($p->tenantId));
    }

    private function uuid(string $id): void
    {
        if (! Str::isUuid($id)) {
            throw new ResourceNotFoundException('Quotation not found.');
        }
    }

    /**
     * @param  array<mixed>  $input
     * @return array<mixed>
     */
    private function canonical(array $input): array
    {
        if (! array_is_list($input)) {
            ksort($input);
        }
        foreach ($input as $key => $value) {
            if (is_array($value)) {
                $input[$key] = $this->canonical($value);
            }
        }

        return $input;
    }
}
