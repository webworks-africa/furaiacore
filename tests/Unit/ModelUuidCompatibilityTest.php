<?php

declare(strict_types=1);

namespace Tests\Unit;

use Domain\Accounts\Models\Account;
use Domain\Transactions\Models\Operation;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

final class ModelUuidCompatibilityTest extends TestCase
{
    public function test_account_generated_identifier_is_uuid_v7(): void
    {
        $id = (new Account)->newUniqueId();

        $this->assertTrue(Uuid::isValid($id));
        $this->assertSame('7', $id[14]);
    }

    public function test_operation_generated_identifier_is_uuid_v7(): void
    {
        $id = (new Operation)->newUniqueId();

        $this->assertTrue(Uuid::isValid($id));
        $this->assertSame('7', $id[14]);
    }
}
