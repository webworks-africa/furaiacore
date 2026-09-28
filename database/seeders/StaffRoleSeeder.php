<?php

declare(strict_types=1);

namespace Database\Seeders;

use Domain\Staff\Models\StaffRole;
use Domain\Staff\Models\StaffRolePermission;
use Illuminate\Database\Seeder;

class StaffRoleSeeder extends Seeder
{
    public function run(): void
    {
        $roles = [
            'OPERATIONS_REVIEWER' => [
                'label' => 'Operations reviewer',
                'permissions' => [
                    ['operation', 'VIEW'],
                    ['operation', 'VIEW_EVIDENCE'],
                    ['reconciliation_run', 'VIEW'],
                    ['reconciliation_exception', 'VIEW'],
                    ['reconciliation_exception', 'VIEW_EVIDENCE'],
                ],
            ],
            'OPERATIONS_APPROVER' => [
                'label' => 'Operations approver',
                'permissions' => [
                    ['operation', 'VIEW'],
                    ['operation', 'VIEW_EVIDENCE'],
                    ['reconciliation_exception', 'VIEW'],
                    ['reconciliation_exception', 'VIEW_EVIDENCE'],
                    ['reconciliation_exception', 'PROPOSE'],
                    ['reconciliation_exception', 'APPROVE'],
                    ['reconciliation_exception', 'REJECT'],
                    ['reconciliation_exception', 'RESOLVE'],
                    ['adjustment', 'APPROVE'],
                    ['adjustment', 'REJECT'],
                    ['adjustment_template', 'VIEW'],
                    ['adjustment_template', 'APPROVE'],
                    ['adjustment_template', 'REJECT'],
                    ['kyc_transition', 'VIEW'],
                    ['kyc_transition', 'VIEW_EVIDENCE'],
                    ['kyc_transition', 'APPROVE'],
                    ['kyc_transition', 'REJECT'],
                ],
            ],
            'RECONCILIATION_ANALYST' => [
                'label' => 'Reconciliation analyst',
                'permissions' => [
                    ['reconciliation_run', 'VIEW'],
                    ['reconciliation_exception', 'VIEW'],
                    ['reconciliation_exception', 'VIEW_EVIDENCE'],
                    ['reconciliation_exception', 'PROPOSE'],
                    ['kyc_transition', 'VIEW'],
                    ['kyc_transition', 'VIEW_EVIDENCE'],
                    ['kyc_transition', 'PROPOSE'],
                ],
            ],
            'FINANCE_CONTROLLER' => [
                'label' => 'Finance controller',
                'permissions' => [
                    ['adjustment', 'VIEW'],
                    ['adjustment', 'VIEW_EVIDENCE'],
                    ['adjustment', 'PROPOSE'],
                    ['adjustment', 'APPROVE'],
                    ['adjustment', 'REJECT'],
                    ['reconciliation_exception', 'VIEW'],
                    ['reconciliation_exception', 'RESOLVE'],
                    ['report', 'EXPORT'],
                    ['adjustment_template', 'VIEW'],
                    ['adjustment_template', 'PROPOSE'],
                    ['adjustment_template', 'APPROVE'],
                    ['adjustment_template', 'REJECT'],
                    ['kyc_transition', 'VIEW'],
                    ['kyc_transition', 'VIEW_EVIDENCE'],
                    ['kyc_transition', 'APPROVE'],
                    ['kyc_transition', 'REJECT'],
                ],
            ],
            'AUDITOR' => [
                'label' => 'Auditor',
                'permissions' => [
                    ['operation', 'VIEW'],
                    ['reconciliation_run', 'VIEW'],
                    ['reconciliation_exception', 'VIEW'],
                    ['audit_event', 'VIEW'],
                    ['report', 'EXPORT'],
                    ['kyc_transition', 'VIEW'],
                    ['kyc_transition', 'VIEW_EVIDENCE'],
                ],
            ],
            'ADMIN' => [
                'label' => 'Administrator',
                'permissions' => [
                    ['staff', 'VIEW'],
                    ['staff', 'OVERRIDE'],
                    ['corridor', 'SUSPEND'],
                    ['operation', 'VIEW'],
                ],
            ],
        ];

        foreach ($roles as $code => $definition) {
            StaffRole::updateOrCreate(
                ['code' => $code],
                ['label' => $definition['label']],
            );

            foreach ($definition['permissions'] as [$resourceKind, $action]) {
                StaffRolePermission::updateOrCreate(
                    [
                        'role_code' => $code,
                        'resource_kind' => $resourceKind,
                        'action' => $action,
                    ],
                    [],
                );
            }
        }
    }
}
