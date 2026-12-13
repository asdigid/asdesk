<?php

namespace Tests\Feature\Policies;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UserPolicyTest extends TestCase
{
    /** @return array<string, array{bool, bool, bool}> */
    public static function accessCases(): array
    {
        return [
            'active administrator' => [true, true, true],
            'suspended administrator' => [true, false, false],
            'active client' => [false, true, false],
            'suspended client' => [false, false, false],
        ];
    }

    #[DataProvider('accessCases')]
    public function test_allows_only_active_administrators(bool $admin, bool $active, bool $allowed): void
    {
        $user = User::factory()->make(['is_admin' => $admin, 'is_active' => $active]);

        $result = Gate::forUser($user)->allows('accessAdmin', User::class);

        $this->assertSame($allowed, $result);
    }
}
