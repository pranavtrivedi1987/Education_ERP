<?php
declare(strict_types=1);
namespace EducationERP\Core\Canteen;
use InvalidArgumentException;
final class CanteenPolicy
{
 public static function validateItem(string $name,string $price): string {
  if(trim($name)===''||mb_strlen($name)>160) throw new InvalidArgumentException('Enter a menu item name up to 160 characters.');
  if(!preg_match('/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/D',trim($price))) throw new InvalidArgumentException('Enter a valid non-negative price with up to two decimals.');
  return number_format((float)$price,2,'.','');
 }
 public static function validateSession(string $name,string $date,string $start,string $end): void {
  if(trim($name)===''||mb_strlen($name)>100) throw new InvalidArgumentException('Enter a meal session name up to 100 characters.');
  $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$date);
  if(!$d||$d->format('Y-m-d')!==$date) throw new InvalidArgumentException('Enter a valid service date.');
  foreach([$start,$end] as $time) if(!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D',$time)) throw new InvalidArgumentException('Enter valid 24-hour meal session times.');
  if($end<=$start) throw new InvalidArgumentException('Meal session end time must follow its start time.');
 }
 public static function validateMealSlot(string $slot): string {
  if(!in_array($slot,['breakfast','lunch','dinner'],true)) throw new InvalidArgumentException('Select breakfast, lunch, or dinner.');
  return $slot;
 }
 public static function validateSubscription(string $slot,string $from,string $until): array {
  self::validateMealSlot($slot);
  $start=\\DateTimeImmutable::createFromFormat('!Y-m-d',$from);
  $end=\\DateTimeImmutable::createFromFormat('!Y-m-d',$until);
  if(!$start||$start->format('Y-m-d')!==$from||!$end||$end->format('Y-m-d')!==$until) throw new InvalidArgumentException('Enter valid subscription dates.');
  if($until<$from) throw new InvalidArgumentException('Subscription end date must be on or after its start date.');
  return ['meal_slot'=>$slot,'valid_from'=>$from,'valid_until'=>$until];
 }
 public static function validateSubscriptionStatus(string $current,string $next): void {
  $allowed=['active'=>['suspended','ended'],'suspended'=>['active','ended'],'ended'=>[]];
  if(!in_array($next,$allowed[$current]??[],true)) throw new InvalidArgumentException('Invalid meal subscription status transition.');
 }
 public static function validateAttendance(string $status): string {
  if(!in_array($status,['served','absent','excused'],true)) throw new InvalidArgumentException('Select served, absent, or excused.');
  return $status;
 }
 public static function validateQuantity(int $quantity): void { if($quantity<1||$quantity>500) throw new InvalidArgumentException('Order quantity must be between 1 and 500.'); }
 public static function validateOrderTransition(string $current,string $next): void { if($current!=='placed'||$next!=='fulfilled') throw new InvalidArgumentException('Only placed orders may be marked fulfilled. Cancelled or fulfilled orders cannot be changed.'); }
}
