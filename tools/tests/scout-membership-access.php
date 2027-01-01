<?php
declare(strict_types=1);

// Exercise access policy without contacting Stripe or a production database.
require __DIR__ . '/../../app/access.php';

final class AccessFixtureStatement {
    private array $row;
    public function __construct(private string $sql, private array $users) {}
    public function execute(array $args): bool {
        $this->row = $this->users[(int)$args[0]] ?? [];
        return true;
    }
    public function fetch(int $mode = 0): array|false {
        return $this->row['membership'] ?? false;
    }
    public function fetchColumn(): bool {
        if (str_contains($this->sql, 'FROM scout_profiles')) {
            if (empty($this->row['active_scout'])) return false;
            preg_match("/r\\.slug IN \\((.*?)\\)/s", $this->sql, $match);
            return in_array("'" . ($this->row['role'] ?? '') . "'", array_map('trim', explode(',', $match[1] ?? '')), true);
        }
        if (str_contains($this->sql, 'FROM user_roles')) {
            return in_array($this->row['role'] ?? '', ['admin', 'owner'], true);
        }
        if (str_contains($this->sql, 'FROM membership_grants')) {
            return (bool)($this->row['grant'] ?? false);
        }
        throw new RuntimeException('Unexpected fixture query');
    }
}
final class AccessFixture {
    public function __construct(private array $users) {}
    public function prepare(string $sql): AccessFixtureStatement {
        return new AccessFixtureStatement($sql, $this->users);
    }
}
function db(): AccessFixture {
    static $fixture = null;
    return $fixture ??= new AccessFixture([
        1 => ['role'=>'scout','active_scout'=>true,'membership'=>['membership_status'=>'none']],
        2 => ['role'=>'scout','active_scout'=>true,'membership'=>['membership_status'=>'active','membership_ends_at'=>null,'stripe_subscription_id'=>'sub_fixture']],
        3 => ['role'=>'master-scout','active_scout'=>true,'membership'=>['membership_status'=>'none']],
        4 => ['role'=>'master-scout','active_scout'=>false,'membership'=>['membership_status'=>'none']],
        5 => ['role'=>'scout','active_scout'=>false,'membership'=>['membership_status'=>'none'],'grant'=>true],
        6 => ['role'=>'scout','active_scout'=>true,'membership'=>['membership_status'=>'complimentary','membership_ends_at'=>'2099-01-01 00:00:00']],
        7 => ['role'=>'admin','membership'=>['membership_status'=>'none']],
        8 => ['role'=>'scout','active_scout'=>true,'membership'=>['membership_status'=>'canceled','membership_ends_at'=>'2000-01-01 00:00:00']],
    ]);
}
foreach ([1=>false,2=>true,3=>true,4=>false,5=>true,6=>true,7=>true,8=>false] as $id=>$expected) {
    if (user_has_member_access($id) !== $expected) {
        throw new RuntimeException("Unexpected access for fixture $id.");
    }
}
foreach ([1=>false,2=>true,3=>false,5=>false,6=>false,8=>false] as $id=>$expected) {
    if (user_has_paid_membership($id) !== $expected) {
        throw new RuntimeException("Unexpected paid membership for fixture $id.");
    }
}
echo "Scout membership access policy checks passed.\n";
