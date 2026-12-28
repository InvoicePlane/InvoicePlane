<?php
require_once __DIR__ . '/Concerns/UsesCodeIgniterModels.php';
require_once __DIR__ . '/AbstractTestCase.php';

$t = new class extends Tests\AbstractTestCase {
    use Tests\Concerns\UsesCodeIgniterModels;
    protected function setUp(): void { parent::setUp(); }
};
$t->setUp();
$ci = $t->bootCodeIgniter();
$ci->session = new class (1, 1) {
    public function __construct(private int $type, private int $id) {}

    public function userdata(string $key): mixed
    {
        return ['user_type' => (string) $this->type, 'user_id' => (string) $this->id][$key] ?? null;
    }
};
$ci->load->model(['clients/mdl_clients', 'projects/mdl_projects']);

echo "GLOBALS[CI] exists: " . (isset($GLOBALS["CI"]) ? "yes" : "no") . "\n";
if (isset($GLOBALS["CI"])) {
    echo "GLOBALS[CI] is object: " . (is_object($GLOBALS["CI"]) ? "yes" : "no") . "\n";
    echo "GLOBALS[CI] === \$ci: " . ($GLOBALS["CI"] === $ci ? "yes" : "no") . "\n";
}
echo "get_instance(): " . (get_instance() ? "object" : "false") . "\n";
if (get_instance()) {
    echo "get_instance() is \$GLOBALS[CI]: " . (get_instance() === $GLOBALS["CI"] ? "yes" : "no") . "\n";
}
echo "\$ci->session->userdata(user_type): " . $ci->session->userdata("user_type") . "\n";
echo "get_instance()->session->userdata(user_type): " . (get_instance() ? get_instance()->session->userdata("user_type") : "N/A") . "\n";
echo "mdl_clients->can_user_access(1): " . ($ci->mdl_clients->can_user_access(1) ? "true" : "false") . "\n";
