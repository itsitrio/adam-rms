<?php

use Money\Money;
use Money\Currency;

const PAYMENT_DISCOUNT_ERROR = "The discount must be a percentage from 0 to 100, on a sales or subrental line";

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
  if (!$payment['payments_muted']) $cacher->adjustPayment($payment['payments_type'], $amount, false);
  $bCMS->auditLog("INSERT", "payments", $insert, $AUTH->data['users_userid'], null, $payment['projects_id']);
  return $insert;
}

class projectFinance
{
  /** The types of payments row that can have a discount: sales and subrentals */
  const DISCOUNT_PAYMENT_TYPES = [2, 3];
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
      return $DBLIB->update("projectsFinanceCache", $dataToUpload, 1); //Update the most recent cache datapoint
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
      default:
        return false;
    }
    return $this->adjust($key, $value, $subtract);
  }
}
