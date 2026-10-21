<?php

declare(strict_types=1);

namespace Domain\BusinessFinance\Services;

use Domain\Accounts\Models\Currency;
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

final class BusinessFinanceService
{
    public function __construct(
        private readonly IdempotencyStore $idempotency,
        private readonly AuditSink $audit,
        private readonly FinanceCalculator $calculator,
    ) {}

    /**
     * Run a related nonmonetary finance service within the same current-scope locks.
     *
     * @param  callable(): array<string, mixed>  $work
     * @return array<string, mixed>
     */
    public function authorized(SandboxPrincipal $principal, string $business, string $permission, callable $work): array
    {
        return $this->transaction(function () use ($principal, $business, $permission, $work): array {
            $this->authorize($principal, strtolower($business), $permission);

            return $work();
        });
    }

    /** @return array<string, mixed> */
    public function settings(SandboxPrincipal $principal, string $business): array
    {
        $business = strtolower($business);
        $principal = new SandboxPrincipal($principal->subjectKind, strtolower($principal->subjectId), strtolower($principal->tenantId));

        return $this->transaction(function () use ($principal, $business): array {
            $this->authorize($principal, $business, 'finance.view');
            $row = DB::table('bf_settings')->where('business_id', $business)->where('tenant_id', $principal->tenantId)->first();
            if ($row !== null && $row->receiving_account_id !== null) {
                $this->receiving($principal, $business, (string) $row->receiving_account_id);
            }

            return ['business_id' => $business, 'version' => $row === null ? 0 : (int) $row->version,
                'receiving_account_id' => $row?->receiving_account_id,
                'settings' => array_replace(['calculation_rule_version' => FinanceCalculator::RULE], $row === null ? [] : json_decode((string) $row->content, true, 512, JSON_THROW_ON_ERROR))];
        });
    }

    /** @return array<string, mixed> */
    public function contacts(SandboxPrincipal $principal, string $business, int $limit = 20, ?string $cursor = null): array
    {
        $business = strtolower($business);
        $principal = new SandboxPrincipal($principal->subjectKind, strtolower($principal->subjectId), strtolower($principal->tenantId));
        $cursor = $cursor === null ? null : strtolower($cursor);

        return $this->transaction(function () use ($principal, $business, $limit, $cursor): array {
            $this->authorize($principal, $business, 'finance.view');
            if ($limit < 1 || $limit > 100 || ($cursor !== null && ! Str::isUuid($cursor))) {
                throw new InvalidFinanceInput('Invalid pagination.');
            }
            $query = DB::table('bf_contacts')->where('business_id', $business)->where('tenant_id', $principal->tenantId)->orderBy('id');
            if ($cursor !== null) {
                $query->where('id', '>', $cursor);
            }
            $rows = $query->limit($limit + 1)->get();
            $more = $rows->count() > $limit;
            $visible = $rows->take($limit);

            return ['data' => $visible->map(fn (\stdClass $row): array => $this->contact($row))->values()->all(),
                'next_cursor' => $more ? $visible->last()?->id : null];
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function preview(SandboxPrincipal $principal, string $business, array $input): array
    {
        $business = strtolower($business);
        $principal = new SandboxPrincipal($principal->subjectKind, strtolower($principal->subjectId), strtolower($principal->tenantId));

        return $this->transaction(function () use ($principal, $business, $input): array {
            $this->authorize($principal, $business, 'documents.draft');
            $this->validate($input, [
                'currency' => 'required|string|size:3', 'lines' => 'required|array|min:1|max:100', 'lines.*' => 'required|array:quantity,unit_minor,discount_percent,tax_percent',
            ]);
            $currency = Currency::query()->where('code', $input['currency'])->where('enabled', true)->first();
            if ($currency === null) {
                throw new InvalidFinanceInput('Unsupported currency.');
            }

            return $this->calculator->calculate($currency->code, $currency->exponent, $input['lines']);
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function mutate(SandboxPrincipal $principal, string $business, string $action, ?string $contactId, array $input, string $key, ?string $requestId = null): array
    {
        $business = strtolower($business);
        $principal = new SandboxPrincipal($principal->subjectKind, strtolower($principal->subjectId), strtolower($principal->tenantId));
        $contactId = $contactId === null ? null : strtolower($contactId);

        return $this->transaction(function () use ($principal, $business, $action, $contactId, $input, $key, $requestId): array {
            if (! in_array($action, ['settings', 'contact.create', 'contact.update', 'contact.archive'], true)) {
                throw new InvalidFinanceInput('Unsupported finance action.');
            }
            $this->authorize($principal, $business, $action === 'settings' ? 'settings.write' : 'contacts.write');
            if (in_array($action, ['contact.update', 'contact.archive'], true) !== ($contactId !== null)) {
                throw new InvalidFinanceInput('Invalid action resource.');
            }
            if (! preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', $key) || ($contactId !== null && ! Str::isUuid($contactId))) {
                throw new InvalidFinanceInput('Valid Idempotency-Key and resource required.');
            }
            $this->validateMutation($action, $input);
            // Lock current selected account even on replay; revoked private references cannot be read back.
            if ($action === 'settings' && isset($input['receiving_account_id'])) {
                $this->receiving($principal, $business, (string) $input['receiving_account_id']);
            }
            $scope = 'bf1:'.hash('sha256', implode(':', [$principal->tenantId, $business, $principal->subjectId, $action, $contactId ?? '']));
            $fingerprint = hash('sha256', json_encode($this->canonical($input), JSON_THROW_ON_ERROR));
            $claim = $this->idempotency->claim($scope, $key, $fingerprint);
            if (! hash_equals($claim->fingerprint, $fingerprint)) {
                throw new IdempotencyConflictException('Idempotency key was used for different inputs.');
            }
            if ($claim->status === IdempotencyStatus::FINAL) {
                $final = $claim->response_body ?? throw new StateConflictException('Final response unavailable.');
                if ($action === 'settings' && isset($final['receiving_account_id'])) {
                    $this->receiving($principal, $business, (string) $final['receiving_account_id']);
                }

                return $final;
            }
            if ($action === 'settings') {
                $response = $this->updateSettings($principal, $business, $input);
                $resource = $business;
            } else {
                $resource = $action === 'contact.create' ? Uuid::v7()->toRfc4122() : ($contactId ?? throw new InvalidFinanceInput('Contact required.'));
                $response = $this->updateContact($principal, $business, $action, $resource, $input);
            }
            $this->audit->append('business_finance.'.$action, 'CUSTOMER', $principal->subjectId, 'BUSINESS_FINANCE', $resource, $requestId, 'SUCCESS', ['business_id' => $business, 'version' => $response['version']]);
            $this->idempotency->finalize($claim, $action === 'contact.create' ? 201 : 200, $response, null);

            return $response;
        });
    }

    /**
     * @param  callable(): array<string, mixed>  $work
     * @return array<string, mixed>
     */
    private function transaction(callable $work): array
    {
        try {
            return DB::transaction(function () use ($work): array {
                $previous = DB::selectOne("SELECT current_setting('lock_timeout') AS value");
                DB::statement("SET LOCAL lock_timeout = '3s'");
                $result = $work();
                DB::selectOne("SELECT set_config('lock_timeout', ?, true)", [(string) $previous?->value]);

                return $result;
            });
        } catch (QueryException $e) {
            if (in_array($e->errorInfo[0] ?? null, ['55P03', '40P01', '40001'], true)) {
                throw new FinanceBusy('Business finance is busy; retry with the same key.');
            }
            throw $e;
        }
    }

    private function authorize(SandboxPrincipal $principal, string $business, string $permission): void
    {
        if (! $principal->isCustomer() || ! Str::isUuid($principal->tenantId) || ! Str::isUuid($principal->subjectId) || ! Str::isUuid($business)) {
            throw new ResourceNotFoundException('Business not found.');
        }
        $row = DB::selectOne('SELECT CASE WHEN public.bf_lock_business(?::uuid, ?::uuid, ?::uuid, ?) THEN 1 ELSE 0 END AS allowed', [$principal->tenantId, $principal->subjectId, $business, $permission]);
        if ($row === null || (int) $row->allowed !== 1) {
            throw new ResourceNotFoundException('Business not found.');
        }
    }

    private function receiving(SandboxPrincipal $principal, string $business, string $account): void
    {
        $row = DB::selectOne('SELECT CASE WHEN public.bf_lock_receiving_account(?::uuid, ?::uuid, ?::uuid) THEN 1 ELSE 0 END AS allowed', [$principal->tenantId, $business, $account]);
        if ($row === null || (int) $row->allowed !== 1) {
            throw new ResourceNotFoundException('Receiving account not found.');
        }
    }

    /** @param array<string, mixed> $input */
    private function validateMutation(string $action, array $input): void
    {
        if ($action !== 'contact.create' && ! is_int($input['expected_version'] ?? null)) {
            throw new InvalidFinanceInput('Integer expected_version required.');
        }
        $rules = $action === 'contact.create' ? [] : ['expected_version' => 'required|integer|min:0|max:2147483646'];
        if ($action === 'settings') {
            $rules += ['display_name' => 'sometimes|required|string|max:160', 'branding_name' => 'sometimes|nullable|string|max:160',
                'payment_instructions' => 'sometimes|nullable|string|max:2000', 'receiving_account_id' => 'sometimes|nullable|uuid',
                'default_currency' => 'sometimes|string|size:3',
                'tax_rules' => 'sometimes|array|list|max:10', 'tax_rules.*' => 'array:id,label,rate_percent',
                'tax_rules.*.id' => 'required|string|regex:/^[A-Z][A-Z0-9_]{0,31}$/D|distinct',
                'tax_rules.*.label' => 'required|string|max:64',
                'tax_rules.*.rate_percent' => 'required|string|max:16',
                'tax_identifiers' => 'sometimes|array|list|max:10', 'tax_identifiers.*' => 'array:label,value',
                'tax_identifiers.*.label' => 'required|string|max:64', 'tax_identifiers.*.value' => 'required|string|max:128'];
        } elseif ($action !== 'contact.archive') {
            $rules += ['name' => ($action === 'contact.create' ? 'required' : 'sometimes|required').'|string|max:160',
                'delivery_preference' => 'sometimes|in:NONE,EMAIL'];
        }
        if ($action !== 'contact.archive') {
            $rules += ['email' => 'sometimes|nullable|email:rfc|max:254', 'phone' => 'sometimes|nullable|string|max:40',
                'address' => 'sometimes|min:1|array:line1,line2,city,region,postal_code,country',
                'address.line1' => 'sometimes|nullable|string|max:160', 'address.line2' => 'sometimes|nullable|string|max:160',
                'address.city' => 'sometimes|nullable|string|max:100', 'address.region' => 'sometimes|nullable|string|max:100',
                'address.postal_code' => 'sometimes|nullable|string|max:32', 'address.country' => 'sometimes|nullable|string|regex:/^[A-Z]{2}$/D'];
        }
        $this->validate($input, $rules);
        if ($action === 'settings') {
            if (isset($input['default_currency']) && ! Currency::query()->where('code', $input['default_currency'])->where('enabled', true)->exists()) {
                throw new InvalidFinanceInput('Unsupported default currency.');
            }
            foreach ($input['tax_rules'] ?? [] as $rule) {
                $this->calculator->validateRate($rule['rate_percent']);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $rules
     */
    private function validate(array $input, array $rules): void
    {
        $keys = array_filter(array_keys($rules), static fn (string $key): bool => ! str_contains($key, '.'));
        if (array_diff(array_keys($input), $keys) !== [] || Validator::make($input, $rules)->fails()) {
            throw new InvalidFinanceInput('Invalid business finance input.');
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function updateSettings(SandboxPrincipal $principal, string $business, array $input): array
    {
        DB::table('bf_settings')->insertOrIgnore(['business_id' => $business, 'tenant_id' => $principal->tenantId, 'content' => '{}']);
        $query = DB::table('bf_settings')->where('business_id', $business)->where('tenant_id', $principal->tenantId);
        $row = (clone $query)->lockForUpdate()->firstOrFail();
        if ((int) $row->version !== (int) $input['expected_version']) {
            throw new StateConflictException('Settings version changed.');
        }
        $account = array_key_exists('receiving_account_id', $input) ? $input['receiving_account_id'] : $row->receiving_account_id;
        if ($account !== null) {
            $this->receiving($principal, $business, (string) $account);
        }
        unset($input['expected_version'], $input['receiving_account_id']);
        $content = array_replace(['calculation_rule_version' => FinanceCalculator::RULE], json_decode((string) $row->content, true, 512, JSON_THROW_ON_ERROR), $input);
        $version = (int) $row->version + 1;
        $query->update(['content' => json_encode((object) $content, JSON_THROW_ON_ERROR), 'receiving_account_id' => $account, 'version' => $version]);

        return ['business_id' => $business, 'version' => $version, 'receiving_account_id' => $account, 'settings' => $content];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function updateContact(SandboxPrincipal $principal, string $business, string $action, string $id, array $input): array
    {
        $query = DB::table('bf_contacts')->where('business_id', $business)->where('tenant_id', $principal->tenantId)->where('id', $id);
        if ($action === 'contact.create') {
            $content = ['delivery_preference' => 'NONE', ...$input];
            $this->delivery($content);
            DB::table('bf_contacts')->insert(['id' => $id, 'business_id' => $business, 'tenant_id' => $principal->tenantId, 'content' => json_encode($content, JSON_THROW_ON_ERROR)]);
        } else {
            $row = (clone $query)->lockForUpdate()->first();
            if ($row === null) {
                throw new ResourceNotFoundException('Contact not found.');
            }
            if ($row->archived_at !== null || (int) $row->version !== (int) $input['expected_version']) {
                throw new StateConflictException('Contact archived or version changed.');
            }
            unset($input['expected_version']);
            $content = array_replace(json_decode((string) $row->content, true, 512, JSON_THROW_ON_ERROR), $input);
            $this->delivery($content);
            $query->update(['content' => json_encode($content, JSON_THROW_ON_ERROR), 'version' => (int) $row->version + 1,
                'archived_at' => $action === 'contact.archive' ? now() : null]);
        }

        return $this->contact($query->firstOrFail());
    }

    /** @param array<string, mixed> $content */
    private function delivery(array $content): void
    {
        if (($content['delivery_preference'] ?? 'NONE') === 'EMAIL' && empty($content['email'])) {
            throw new InvalidFinanceInput('Email delivery requires an email address.');
        }
    }

    /** @return array<string, mixed> */
    private function contact(\stdClass $row): array
    {
        return ['id' => $row->id, 'business_id' => $row->business_id, 'version' => (int) $row->version,
            'archived' => $row->archived_at !== null, 'contact' => json_decode((string) $row->content, true, 512, JSON_THROW_ON_ERROR)];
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
