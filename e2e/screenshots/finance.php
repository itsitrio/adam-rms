<?php
/*
 * The second half of the demo seed (seed.php): works out each project's money with the app's own code
 * (projectFinancials() in src/api/projects/data.php), adds what the clients paid (all of it, or half as a deposit),
 * and writes every project's finance cache (projectsFinanceCache) as data.php does, so the totals on the project
 * pages, the project list, clients, receivables and reports all agree.
 *
 * Reads seed.php's output (JSON) on stdin. Runs as the business's owner, with a stand-in for the logged-in session.
 */
$seed = json_decode(stream_get_contents(STDIN), true);
if (!$seed or !isset($seed['instanceId'])) {
    fwrite(STDERR, "Pass seed.php's output on stdin\n");
    exit(1);
}
$_SERVER['SCRIPT_FILENAME'] = __FILE__; // So data.php knows it is included, and doesn't answer a request
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../../src/api/apiHead.php';

/** Stands in for the logged-in owner: data.php only reads who they are, their business, and checks PROJECTS:VIEW */
class SeedAuth
{
    public $login = true;
    public $data;
    public function __construct($user, $instance)
    {
        $this->data = $user + ["instance" => $instance, "instance_ids" => [$instance['instances_id']], "viewSiteAs" => false];
    }
    public function instancePermissionCheck($permission) { return true; }
    public function serverPermissionCheck($permission) { return true; }
}
$DBLIB->where("instances_id", $seed['instanceId']);
$instance = $DBLIB->getOne("instances");
$DBLIB->where("users_userid", $seed['users']['rachel']);
$GLOBALS['AUTH'] = $AUTH = new SeedAuth($DBLIB->getOne("users"), $instance);

// Including data.php defines projectDetails() and projectFinancials(); it also works out one project as a request would
$_GET['id'] = reset($seed['projects']);
ob_start();
require __DIR__ . '/../../src/api/projects/data.php';
ob_end_clean();

foreach ($seed['paymentPlan'] as $payment) {
    $financials = projectFinancials(projectDetails($payment['projects_id']));
    $total = $financials['payments']['subTotal']; // Everything the client is charged, before what they have paid
    $amount = $payment['share'] === "half" ? $total->divide(2, Money\Money::ROUND_HALF_UP) : $total;
    $DBLIB->insert("payments", [
        "payments_amount" => $amount->getAmount(), "payments_quantity" => 1, "payments_type" => 1, "payments_reference" => $payment['payments_reference'],
        "payments_date" => $payment['payments_date'], "payments_method" => $payment['payments_method'], "payments_comment" => $payment['share'] === "half" ? "Deposit (50%)" : null, "projects_id" => $payment['projects_id'],
    ]);
}

// The cache, as data.php writes it for a project that has none
$DBLIB->where("projects_id", array_values($seed['projects']), "IN");
$DBLIB->delete("projectsFinanceCache");
foreach ($seed['projects'] as $projectId) {
    $financials = projectFinancials(projectDetails($projectId));
    $DBLIB->insert("projectsFinanceCache", [
        "projects_id" => $projectId,
        "projectsFinanceCache_timestamp" => date("Y-m-d H:i:s"),
        "projectsFinanceCache_equipmentSubTotal" => $financials['prices']['subTotal']->getAmount(),
        "projectsFinanceCache_equiptmentDiscounts" => $financials['prices']['discounts']->getAmount(),
        "projectsFinanceCache_equiptmentTotal" => $financials['prices']['total']->getAmount(),
        "projectsFinanceCache_salesTotal" => $financials['payments']['sales']['total']->getAmount(),
        "projectsFinanceCache_staffTotal" => $financials['payments']['staff']['total']->getAmount(),
        "projectsFinanceCache_externalHiresTotal" => $financials['payments']['subHire']['total']->getAmount(),
        "projectsFinanceCache_paymentsReceived" => $financials['payments']['received']['total']->getAmount(),
        "projectsFinanceCache_grandTotal" => $financials['payments']['total']->getAmount(),
        "projectsFinanceCache_mass" => $financials['mass'],
        "projectsFinanceCache_value" => $financials['value']->getAmount(),
    ]);
}
echo "Payments added and finance cache written for " . count($seed['projects']) . " projects\n";
