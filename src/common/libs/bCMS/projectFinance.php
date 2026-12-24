<?php

use Money\Money;
use Money\Currency;

const PAYMENT_DISCOUNT_ERROR = "The discount must be a percentage from 0 to 100, on a sales, subrental or staff line or a project discount";
const PROJECT_DISCOUNT_ERROR = "A discount is either an amount or a percentage of the project's total, not both";
const PAYMENT_MASS_ERROR = "The weight must be a number, on a subrental line";

/**
 * Adds a line to a project's finances, and to its running totals unless it's muted. The caller has checked the project and
 * what is being added, and saves $cacher
 *
 * @param array $payment the columns of payments
 * @return int|false its ID, or false if it couldn't be added
 */
function projectPaymentInsert(array $payment, projectFinanceCacher $cacher)
{
  global $DBLIB, $AUTH, $bCMS;
  $insert = $DBLIB->insert("payments", $payment);
  if (!$insert) return false;
  $amount = projectFinance::paymentPrice($payment + ['payments_discount' => null], new Currency($AUTH->data['instance']['instances_config_currency']));
  if (!$payment['payments_muted']) {
    $cacher->adjustPayment($payment['payments_type'], $amount, false);
    $cacher->adjust('projectsFinanceCache_mass', projectFinance::paymentMass($payment), false);
  }
  $bCMS->auditLog("INSERT", "payments", $insert, $AUTH->data['users_userid'], null, $payment['projects_id']);
  return $insert;
}

class projectFinance
{
  /** The type of payments row that is a discount on the whole project, which is never a line the client is charged for */
  const PROJECT_DISCOUNT_TYPE = 5;
  /** The types of payments row that can have a percentage: sales, subrentals and staff as a discount on the line, and a discount on the whole project as how much it is */
  const DISCOUNT_PAYMENT_TYPES = [2, 3, 4, self::PROJECT_DISCOUNT_TYPE];
  /**
   * What the client is charged for a finance line, from its row: its price times its quantity, less its discount. Everything that
   * works out a line's price has to round it here, so that the running totals, documents and reports agree
   */
  public static function paymentPrice($row, $currency)
  {
    $price = (new Money($row['payments_amount'], $currency))->multiply($row['payments_quantity']);
    return $row['payments_discount'] > 0 ? $price->multiply(1 - ($row['payments_discount'] / 100)) : $price;
  }
  /**
   * The discount to store for a finance line from what was entered: a percentage with up to two decimals, null for none (empty or 0), or
   * false if it isn't one or this type of line can't have it
   */
  public static function paymentDiscount($value, $type)
  {
    $value = is_scalar($value) ? trim((string) $value) : ($value === null ? "" : "invalid");
    if ($value === "") return null;
    if (!preg_match('/^\d{1,3}(\.\d{1,2})?$/D', $value) or floatval($value) > 100) return false;
    if (floatval($value) == 0) return null;
    return in_array($type, self::DISCOUNT_PAYMENT_TYPES) ? $value : false;
  }
  /**
   * What a project's discounts (payments rows of type 5) take off it, given everything it charges ($gross: equipment after its
   * own discounts, sales, subrentals and staff). A percentage is of $gross whatever the other discounts are, and they are taken
   * in the order they were added, each one only as far as there is anything left to take off. The running totals, the
   * project's pages and its documents all work it out here
   *
   * @return array ["amounts" => [payments_id => Money], "total" => Money]
   */
  public static function projectDiscounts(array $rows, Money $gross): array
  {
    usort($rows, fn($a, $b) => [$a['payments_date'], $a['payments_id']] <=> [$b['payments_date'], $b['payments_id']]);
    $zero = new Money(0, $gross->getCurrency());
    $left = $gross->isNegative() ? $zero : $gross;
    $amounts = [];
    foreach ($rows as $row) {
      $amount = $row['payments_discount'] > 0 ? $gross->multiply($row['payments_discount'] / 100) : new Money($row['payments_amount'], $gross->getCurrency());
      if ($amount->isNegative()) $amount = $zero;
      if ($amount->greaterThan($left)) $amount = $left;
      $left = $left->subtract($amount);
      $amounts[$row['payments_id']] = $amount;
    }
    return ["amounts" => $amounts, "total" => $zero->add(...array_values($amounts))];
  }
  /** What a discount on the whole project is called where it is listed: its own description, with its percentage if it is one */
  public static function projectDiscountLabel(array $row): string
  {
    $label = trim((string) $row['payments_comment']);
    return ($label === "" ? "Discount" : $label) . ($row['payments_discount'] > 0 ? " (" . ((float) $row['payments_discount']) . "%)" : "");
  }
  /**
   * Makes a project's running totals take its discounts into account, after anything it charges or a discount has changed:
   * what they come to is kept, and comes off the grand total
   */
  public static function applyProjectDiscounts($projectId): bool
  {
    global $DBLIB, $AUTH;
    $DBLIB->where("projects_id", $projectId);
    $DBLIB->orderBy("projectsFinanceCache_timestamp", "DESC");
    $cache = $DBLIB->getOne("projectsFinanceCache");
    if (!$cache) return true;
    $DBLIB->where("projects_id", $projectId);
    $DBLIB->where("payments_deleted", 0);
    $DBLIB->where("payments_type", self::PROJECT_DISCOUNT_TYPE);
    $rows = $DBLIB->get("payments", null, ["payments_id", "payments_date", "payments_amount", "payments_discount"]) ?: [];
    if (!$rows and $cache['projectsFinanceCache_projectDiscounts'] == 0) return true;
    $gross = new Money($cache['projectsFinanceCache_equiptmentTotal'] + $cache['projectsFinanceCache_salesTotal'] + $cache['projectsFinanceCache_staffTotal'] + $cache['projectsFinanceCache_externalHiresTotal'], new Currency($AUTH->data['instance']['instances_config_currency']));
    $discount = (int) self::projectDiscounts($rows, $gross)['total']->getAmount();
    $DBLIB->where("projectsFinanceCache_id", $cache['projectsFinanceCache_id']);
    return (bool) $DBLIB->update("projectsFinanceCache", ["projectsFinanceCache_projectDiscounts" => $discount, "projectsFinanceCache_grandTotal" => (int) $gross->getAmount() - $discount - $cache['projectsFinanceCache_paymentsReceived']]);
  }
  /**
   * What one unit of a subrental line weighs, in kg, from what was entered ($unit is the massUnit the form sent, as for massFieldsToKg()): null for none (empty or 0),
   * or false if it isn't a weight or this type of line can't have one
   */
  public static function paymentMassInput($value, $type, $unit = null)
  {
    $value = is_scalar($value) ? trim((string) $value) : ($value === null ? "" : "invalid");
    if ($value === "") return null;
    if (!preg_match('/^\d{1,9}(\.\d{1,5})?$/D', $value)) return false;
    if (floatval($value) == 0) return null;
    if ($type != 3) return false;
    return massFieldsToKg(["mass" => $value, "massUnit" => $unit], ["mass"])["mass"];
  }
  /** What a finance line weighs altogether, in kg: only subrental lines can weigh anything */
  public static function paymentMass($row): float
  {
    return ($row['payments_type'] == 3 and ($row['payments_mass'] ?? null) > 0) ? floatval($row['payments_mass']) * max(1, intval($row['payments_quantity'])) : 0.0;
  }
  /**
   * The day or week rate an asset assignment is charged at ($rate is "dayRate" or "weekRate"): the rate saved on
   * the assignment when the asset was added to the project, or if none was saved, the asset's own rate or its type's.
   * $row needs whichever of assetsAssignments_*, assets_* and assetTypes_* it has.
   */
  public static function assignmentRate($row, $rate)
  {
    return $row['assetsAssignments_' . $rate] ?? $row['assets_' . $rate] ?? $row['assetTypes_' . $rate] ?? null;
  }
  /** The asset's current day or week rate: its own if it has one, otherwise its type's */
  public static function currentRate($row, $rate)
  {
    return $row['assets_' . $rate] ?? $row['assetTypes_' . $rate] ?? null;
  }
  /**
   * How one unit of an asset assignment was priced, to show on documents - e.g. "1 wk × £50.00 + 3 days × £10.00",
   * "Fixed price" if it was given a custom price, "Not charged" if it's excluded from the totals, or null if the
   * project's duration is nothing. $priceMaths is what durationMaths() gives
   */
  public static function rateBreakdown($asset, $priceMaths, $moneyFormatter, $currency)
  {
    if ($asset['assetsAssignments_excludedFromTotals'] == 1) return "Not charged";
    if ($asset['assetsAssignments_customPrice'] != null) return "Fixed price"; //As the price works it out, a custom price of 0 is none
    $parts = [];
    if (intval($priceMaths['weeks']) > 0) $parts[] = intval($priceMaths['weeks']) . (intval($priceMaths['weeks']) == 1 ? " wk" : " wks") . " × " . $moneyFormatter->format(new Money(self::assignmentRate($asset, 'weekRate') ?? 0, $currency));
    if (intval($priceMaths['days']) > 0) $parts[] = intval($priceMaths['days']) . (intval($priceMaths['days']) == 1 ? " day" : " days") . " × " . $moneyFormatter->format(new Money(self::assignmentRate($asset, 'dayRate') ?? 0, $currency));
    return count($parts) > 0 ? implode(" + ", $parts) : null;
  }
  /** A unit's rateBreakdown() for a number of units: "(1 wk × £50.00 + 3 days × £10.00) × 2" */
  public static function rateBreakdownTimes($unitBreakdown, $quantity)
  {
    if ($unitBreakdown === null or $quantity <= 1 or $unitBreakdown == "Not charged") return $unitBreakdown;
    if ($unitBreakdown == "Fixed price") return "Fixed price × " . $quantity;
    return (str_contains($unitBreakdown, " + ") ? "(" . $unitBreakdown . ")" : $unitBreakdown) . " × " . $quantity;
  }
  public function durationMathsByDates($start, $end)
  {
    $start = strtotime(date("d F Y 00:00:00", strtotime($start)));
    $end = strtotime(date("d F Y 23:59:59", strtotime($end)));
    $diff = ceil(($end - $start) / 86400);
    if ($diff < 1) $diff = 1;
    return ["days" => $diff, "weeks" => 0, "calendarDays" => $diff];
  }
  public function durationMaths($projects_id)
  {
    global $DBLIB;
    $DBLIB->where("projects_id", $projects_id);
    $project = $DBLIB->getone("projects", ["projects_dates_finances_days", "projects_dates_finances_weeks", "projects_dates_deliver_start", "projects_dates_deliver_end"]);
    if (!$project) return false;

    if ($project['projects_dates_finances_days'] !== NULL and $project['projects_dates_finances_weeks'] !== NULL) {
      $rawDays = $this->durationMathsByDates($project['projects_dates_deliver_start'], $project['projects_dates_deliver_end']);
      return ["days" => $project['projects_dates_finances_days'], "weeks" => $project['projects_dates_finances_weeks'], "calendarDays" => $rawDays['days']];
    } else {
      return $this->durationMathsByDates($project['projects_dates_deliver_start'], $project['projects_dates_deliver_end']);
    }
  }
}
class projectFinanceCacher
{
  //This class assumes that the projectid has been validated as within the instance
  private $data, $projectid;
  private $changesMade = false;
  public function __construct($projectid)
  {
    global $AUTH;
    //Reset the data
    $this->projectid = $projectid;
    $this->data = [
      "projectsFinanceCache_equipmentSubTotal" => new Money(null, new Currency($AUTH->data['instance']['instances_config_currency'])),
      "projectsFinanceCache_equiptmentDiscounts" => new Money(null, new Currency($AUTH->data['instance']['instances_config_currency'])),
      "projectsFinanceCache_salesTotal" => new Money(null, new Currency($AUTH->data['instance']['instances_config_currency'])),
      "projectsFinanceCache_staffTotal" => new Money(null, new Currency($AUTH->data['instance']['instances_config_currency'])),
      "projectsFinanceCache_externalHiresTotal" => new Money(null, new Currency($AUTH->data['instance']['instances_config_currency'])),
      "projectsFinanceCache_paymentsReceived" => new Money(null, new Currency($AUTH->data['instance']['instances_config_currency'])),
      "projectsFinanceCache_value" => new Money(null, new Currency($AUTH->data['instance']['instances_config_currency'])),
      "projectsFinanceCache_mass" => 0.0
    ];
  }
  public function save()
  {
    //Process the changes at the end of the script
    global $DBLIB;
    if ($this->changesMade) {
      $dataToUpload = [];
      foreach ($this->data as $key => $value) {
        //Put it into a format for mysql
        if ($key != 'projectsFinanceCache_mass') $value = $value->getAmount();
        if ($value != 0) $dataToUpload[$key] = $DBLIB->inc($value);
      }
      $dataToUpload['projectsFinanceCache_timestampUpdated'] = date("Y-m-d H:i:s");
      $dataToUpload['projectsFinanceCache_equiptmentTotal'] = $DBLIB->inc($this->data["projectsFinanceCache_equipmentSubTotal"]->subtract($this->data['projectsFinanceCache_equiptmentDiscounts'])->getAmount());
      $dataToUpload['projectsFinanceCache_grandTotal'] = $DBLIB->inc((($this->data["projectsFinanceCache_equipmentSubTotal"]->subtract($this->data['projectsFinanceCache_equiptmentDiscounts']))->add($this->data['projectsFinanceCache_salesTotal'], $this->data['projectsFinanceCache_staffTotal'], $this->data["projectsFinanceCache_externalHiresTotal"])->subtract($this->data['projectsFinanceCache_paymentsReceived']))->getAmount());
      $DBLIB->where("projects_id", $this->projectid);
      $DBLIB->orderBy("projectsFinanceCache_timestamp", "DESC");
      if (!$DBLIB->update("projectsFinanceCache", $dataToUpload, 1)) return false; //Update the most recent cache datapoint
      return projectFinance::applyProjectDiscounts($this->projectid); //What its discounts take off follows what has changed
    } else return true;
  }
  public function adjust($key, $value, $subtract = false)
  {
    if ($key == 'projectsFinanceCache_mass' and ($value !== 0 or $value !== null)) {
      $this->changesMade = true;
      if ($subtract) $value = -1 * $value;
      $this->data[$key] += $value;
    } else {
      $this->changesMade = true;
      //Ensure value is a Money object
      if (!($value instanceof Money)) {
        global $AUTH;
        $value = new Money($value, new Currency($AUTH->data['instance']['instances_config_currency']));
      }
      if ($subtract) {
        $this->data[$key] = $this->data[$key]->subtract($value);
      } else {
        $this->data[$key] = $this->data[$key]->add($value);
      }
    }
  }
  public function adjustPayment($paymentType, $value, $subtract = false)
  {
    switch ($paymentType) {
      case 1:
        $key = 'projectsFinanceCache_paymentsReceived';
        break;
      case 2:
        $key = 'projectsFinanceCache_salesTotal';
        break;
      case 3:
        $key = 'projectsFinanceCache_externalHiresTotal';
        break;
      case 4:
        $key = 'projectsFinanceCache_staffTotal';
        break;
      case projectFinance::PROJECT_DISCOUNT_TYPE:
        $this->changesMade = true; //save() works out what the project's discounts come to
        return;
      default:
        return false;
    }
    return $this->adjust($key, $value, $subtract);
  }
}
