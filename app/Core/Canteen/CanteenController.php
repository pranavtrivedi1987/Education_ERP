<?php
declare(strict_types=1);
namespace EducationERP\Core\Canteen;
use EducationERP\Core\Accounting\AccountingPolicy;
use EducationERP\Core\Auth\AuthenticationGuard;
use EducationERP\Core\Auth\AuthorizationException;
use EducationERP\Core\Auth\AuthorizationService;
use EducationERP\Core\Http\Request;
use EducationERP\Core\Http\Response;
use EducationERP\Core\MultiTenancy\TenantContext;
use EducationERP\Core\MultiTenancy\TenantContextResolver;
use EducationERP\Core\Security\CsrfTokenManager;
use InvalidArgumentException;
use PDO;
use Throwable;

final class CanteenController
{
 public function __construct(private readonly PDO $db) {}
 public function index(Request $r): Response {
  $s=$this->scope($r,'canteen.view'); if($s instanceof Response)return $s; [$u,$c]=$s; $t=$u->tenantId;$i=(int)$c->institutionId;
  $items=$this->rows("SELECT i.*,c.category_name FROM can_items i LEFT JOIN can_categories c ON c.tenant_id=i.tenant_id AND c.institution_id=i.institution_id AND c.category_id=i.category_id WHERE i.tenant_id=? AND i.institution_id=? ORDER BY i.status,i.item_name",[$t,$i]);
  $sessions=$this->rows("SELECT * FROM can_meal_sessions WHERE tenant_id=? AND institution_id=? ORDER BY service_date DESC,starts_at DESC LIMIT 100",[$t,$i]);
  $sales=$this->one("SELECT COUNT(*) orders_count,COALESCE(SUM(total_amount),0) sales_total FROM can_orders WHERE tenant_id=? AND institution_id=? AND order_status<>'cancelled'",[$t,$i]);
  $html='<h1>Canteen &amp; mess management</h1><p>Manage the menu, meal service windows and order sales. <a href="/canteen/reports?institution_id='.$i.'">Date-wise settlement and receipt report</a> · <a href="/canteen/refunds?institution_id='.$i.'">Refunds &amp; reconciliation</a></p><h2>Sales summary</h2><p>Orders: '.(int)($sales['orders_count']??0).' · Sales: ₹'.number_format((float)($sales['sales_total']??0),2).'</p>';
  if($this->allows($u,$c,'canteen.catalog.manage')) {
   $html.='<h2>Add category</h2><form method="post" action="/canteen/category">'.$this->hidden($c).'<label>Category <input name="category_name" maxlength="120" required></label><button>Add category</button></form><h2>Add menu item</h2><form method="post" action="/canteen/item">'.$this->hidden($c).'<label>Item name <input name="item_name" maxlength="160" required></label><label>Description <input name="description" maxlength="500"></label><label>Price <input name="unit_price" type="number" min="0" step="0.01" required></label><button>Add item</button></form>';
  }
  if($this->allows($u,$c,'canteen.sessions.manage')) {
   $html.='<h2>Create meal session</h2><form method="post" action="/canteen/session">'.$this->hidden($c).'<label>Session <input name="session_name" maxlength="100" placeholder="Breakfast, Lunch..." required></label><label>Meal slot <select name="meal_slot" required><option value="breakfast">Breakfast</option><option value="lunch" selected>Lunch</option><option value="dinner">Dinner</option></select></label><label>Date <input type="date" name="service_date" required></label><label>Starts <input type="time" name="starts_at" required></label><label>Ends <input type="time" name="ends_at" required></label><button>Create session</button></form>';
  }
  $html.='<h2>Menu</h2><table><tr><th>Item</th><th>Category</th><th>Price</th><th>Status</th></tr>';
  foreach($items as $v)$html.='<tr><td>'.$this->e($v['item_name']).'</td><td>'.$this->e($v['category_name']??'—').'</td><td>₹'.number_format((float)$v['unit_price'],2).'</td><td>'.$this->e($v['status']).'</td></tr>';
  $html.='</table><h2>Meal sessions</h2><table><tr><th>Session</th><th>Meal</th><th>Date</th><th>Time</th><th>Status</th><th>Action</th></tr>';
  foreach($sessions as $v){$html.='<tr><td>'.$this->e($v['session_name']).'</td><td>'.$this->e(ucfirst($v['meal_slot'])).'</td><td>'.$this->e($v['service_date']).'</td><td>'.$this->e(substr($v['starts_at'],0,5).'–'.substr($v['ends_at'],0,5)).'</td><td>'.$this->e($v['status']).'</td><td>';
   if($this->allows($u,$c,'canteen.sessions.manage')&&in_array($v['status'],['scheduled','open'],true)) foreach(($v['status']==='scheduled'?['open'=>'Open','cancelled'=>'Cancel']:['closed'=>'Close']) as $next=>$label) $html.='<form method="post" action="/canteen/session/status" style="display:inline">'.$this->hidden($c).'<input type="hidden" name="session_id" value="'.(int)$v['session_id'].'"><input type="hidden" name="status" value="'.$next.'"><button>'.$label.'</button></form>';
   $html.='</td></tr>';
  }
  $html.='</table>';
  if($this->allows($u,$c,'canteen.orders.create')) {
   $open=array_values(array_filter($sessions,static fn($x)=>$x['status']==='open'));
   if($open&&$items){$html.='<h2>Place order</h2><form method="post" action="/canteen/order">'.$this->hidden($c).'<label>Meal session <select name="session_id" required>';
    foreach($open as $v)$html.='<option value="'.(int)$v['session_id'].'">'.$this->e($v['session_name'].' — '.$v['service_date']).'</option>';
    $html.='</select></label><label>Customer / student <input name="customer_label" maxlength="150"></label><label>Menu item <select name="item_id" required>';
    foreach($items as $v)if($v['status']==='active')$html.='<option value="'.(int)$v['item_id'].'">'.$this->e($v['item_name'].' — ₹'.$v['unit_price']).'</option>';
    $html.='</select></label><label>Quantity <input type="number" name="quantity" min="1" max="500" value="1" required></label><button>Place order</button></form>';}
  }
  $orders=$this->rows("SELECT o.order_id,o.order_number,o.customer_label,o.order_status,o.total_amount,o.created_at,s.session_name,COALESCE(SUM(CASE WHEN p.status='posted' THEN a.allocated_amount-COALESCE((SELECT SUM(rf.amount) FROM fin_refunds rf WHERE rf.tenant_id=a.tenant_id AND rf.institution_id=a.institution_id AND rf.payment_id=a.payment_id AND rf.status='processed'),0) ELSE 0 END),0) AS paid_amount FROM can_orders o INNER JOIN can_meal_sessions s ON s.tenant_id=o.tenant_id AND s.institution_id=o.institution_id AND s.session_id=o.session_id LEFT JOIN can_order_payment_allocations a ON a.tenant_id=o.tenant_id AND a.institution_id=o.institution_id AND a.order_id=o.order_id LEFT JOIN fin_payments p ON p.tenant_id=a.tenant_id AND p.institution_id=a.institution_id AND p.payment_id=a.payment_id WHERE o.tenant_id=? AND o.institution_id=? GROUP BY o.order_id,o.order_number,o.customer_label,o.order_status,o.total_amount,o.created_at,s.session_name ORDER BY o.order_id DESC LIMIT 200",[$t,$i]);
  $methods=$this->allows($u,$c,'canteen.orders.manage')?$this->rows('SELECT payment_method_id,method_name,requires_reference FROM fin_payment_methods WHERE tenant_id=? AND institution_id=? AND is_active=1 ORDER BY method_name',[$t,$i]):[];
  $html.='<h2>Recent orders &amp; sales</h2><table><tr><th>Order</th><th>Session</th><th>Customer</th><th>Status</th><th>Total</th><th>Paid</th><th>Balance</th><th>Payment</th></tr>';
  foreach($orders as $o){
   $balance=max(0,(int)round((float)$o['total_amount']*100)-(int)round((float)$o['paid_amount']*100));
   $html.='<tr><td>'.$this->e($o['order_number']).'</td><td>'.$this->e($o['session_name']).'</td><td>'.$this->e($o['customer_label']??'—').'</td><td>'.$this->e($o['order_status']).'</td><td>₹'.number_format((float)$o['total_amount'],2).'</td><td>₹'.number_format((float)$o['paid_amount'],2).'</td><td>₹'.number_format($balance/100,2).'</td><td>';
   if($this->allows($u,$c,'canteen.orders.manage')&&$balance>0&&$o['order_status']!=='cancelled'&&$methods!==[]){
    $html.='<form method="post" action="/canteen/order/payment">'.$this->hidden($c).'<input type="hidden" name="order_id" value="'.(int)$o['order_id'].'"><label>Method <select name="payment_method_id" required>';
    foreach($methods as $m)$html.='<option value="'.(int)$m['payment_method_id'].'">'.$this->e($m['method_name']).'</option>';
    $html.='</select></label><label>Amount <input name="amount" type="number" min="0.01" max="'.number_format($balance/100,2,'.','').'" step="0.01" value="'.number_format($balance/100,2,'.','').'" required></label><label>Reference <input name="reference" maxlength="190"></label><button>Record payment</button></form>';
   }elseif($balance===0){$html.='Paid in full';}elseif($this->allows($u,$c,'canteen.orders.manage')){$html.='Configure an active payment method first.';}
   if($this->allows($u,$c,'canteen.orders.manage')&&$o['order_status']==='placed')$html.='<form method="post" action="/canteen/order/fulfil">'.$this->hidden($c).'<input type="hidden" name="order_id" value="'.(int)$o['order_id'].'"><button>Mark fulfilled</button></form>';
   $html.='</td></tr>';
  }
  $html.='</table>';
  $canManageSubscriptions=$this->allows($u,$c,'canteen.subscriptions.manage');
  $canViewAttendance=$this->allows($u,$c,'canteen.attendance.view');
  $canManageAttendance=$this->allows($u,$c,'canteen.attendance.manage');
  if($canManageSubscriptions||$canViewAttendance||$canManageAttendance){
   $subscriptions=($canManageSubscriptions||$canManageAttendance)?$this->rows("SELECT sub.subscription_id,sub.subscription_number,sub.meal_slot,sub.valid_from,sub.valid_until,sub.status,sub.enrollment_id,sub.student_id,s.student_number,s.first_name,s.middle_name,s.last_name FROM can_meal_subscriptions sub INNER JOIN stu_students s ON s.tenant_id=sub.tenant_id AND s.student_id=sub.student_id WHERE sub.tenant_id=? AND sub.institution_id=? ORDER BY sub.subscription_id DESC LIMIT 300",[$t,$i]):[];
   $activeEnrollments=$canManageSubscriptions?$this->rows("SELECT e.enrollment_id,e.student_id,e.enrollment_number,s.student_number,s.first_name,s.middle_name,s.last_name FROM stu_student_enrollments e INNER JOIN stu_students s ON s.tenant_id=e.tenant_id AND s.student_id=e.student_id WHERE e.tenant_id=? AND e.institution_id=? AND e.status='active' AND s.status='active' AND s.deleted_at IS NULL ORDER BY s.first_name,s.last_name,s.student_number LIMIT 1000",[$t,$i]):[];
   if($canManageSubscriptions||$canManageAttendance){
   $html.='<h2>Student meal subscriptions</h2>';
   if($canManageSubscriptions){
    $html.='<form method="post" action="/canteen/subscription">'.$this->hidden($c).'<label>Active student enrollment <select name="enrollment_id" required><option value="">Select student</option>';
    foreach($activeEnrollments as $e){$studentName=trim($e['first_name'].' '.($e['middle_name']??'').' '.($e['last_name']??''));$html.='<option value="'.(int)$e['enrollment_id'].'">'.$this->e($e['student_number'].' — '.$studentName.' — '.$e['enrollment_number']).'</option>';}
    $html.='</select></label><label>Meal slot <select name="meal_slot" required><option value="breakfast">Breakfast</option><option value="lunch">Lunch</option><option value="dinner">Dinner</option></select></label><label>Valid from <input type="date" name="valid_from" required></label><label>Valid until <input type="date" name="valid_until" required></label><button>Create subscription</button></form>';
   }
   $html.='<table><tr><th>Subscription</th><th>Student</th><th>Meal</th><th>Validity</th><th>Status</th><th>Action</th></tr>';
   foreach($subscriptions as $sub){$studentName=trim($sub['first_name'].' '.($sub['middle_name']??'').' '.($sub['last_name']??''));$html.='<tr><td>'.$this->e($sub['subscription_number']).'</td><td>'.$this->e($sub['student_number'].' — '.$studentName).'</td><td>'.$this->e(ucfirst($sub['meal_slot'])).'</td><td>'.$this->e($sub['valid_from'].' to '.$sub['valid_until']).'</td><td>'.$this->e($sub['status']).'</td><td>';
    if($canManageSubscriptions&&$sub['status']!=='ended')foreach(($sub['status']==='active'?['suspended'=>'Suspend','ended'=>'End']:['active'=>'Reactivate','ended'=>'End']) as $next=>$label)$html.='<form method="post" action="/canteen/subscription/status" style="display:inline">'.$this->hidden($c).'<input type="hidden" name="subscription_id" value="'.(int)$sub['subscription_id'].'"><input type="hidden" name="status" value="'.$next.'"><button>'.$label.'</button></form>';
    $html.='</td></tr>';
   }
   if(!$subscriptions)$html.='<tr><td colspan="6">No meal subscriptions.</td></tr>';
   $html.='</table>';
   $eligibleSessions=array_values(array_filter($sessions,static fn($x)=>in_array($x['status'],['open','closed'],true)));
   $activeSubs=array_values(array_filter($subscriptions,static fn($x)=>$x['status']==='active'));
   if($canManageAttendance){
    $html.='<h2>Record meal attendance</h2><form method="post" action="/canteen/attendance/mark">'.$this->hidden($c).'<label>Meal session <select name="session_id" required><option value="">Select session</option>';
    foreach($eligibleSessions as $session)$html.='<option value="'.(int)$session['session_id'].'">'.$this->e($session['session_name'].' — '.ucfirst($session['meal_slot']).' — '.$session['service_date']).'</option>';
    $html.='</select></label><label>Student subscription <select name="subscription_id" required><option value="">Select subscription</option>';
    foreach($activeSubs as $sub){$studentName=trim($sub['first_name'].' '.($sub['middle_name']??'').' '.($sub['last_name']??''));$html.='<option value="'.(int)$sub['subscription_id'].'">'.$this->e($sub['subscription_number'].' — '.$sub['student_number'].' '.$studentName.' — '.ucfirst($sub['meal_slot'])).'</option>';}
    $html.='</select></label><label>Attendance <select name="attendance_status" required><option value="served">Served</option><option value="absent">Absent</option><option value="excused">Excused</option></select></label><button>Save attendance</button></form>';
   }
   }
   if($canViewAttendance||$canManageAttendance){
    $attendance=$this->rows("SELECT a.attendance_id,a.attendance_status,a.marked_at,sess.session_name,sess.meal_slot,sess.service_date,sub.subscription_number,st.student_number,st.first_name,st.middle_name,st.last_name FROM can_meal_attendance a INNER JOIN can_meal_sessions sess ON sess.tenant_id=a.tenant_id AND sess.institution_id=a.institution_id AND sess.session_id=a.session_id INNER JOIN can_meal_subscriptions sub ON sub.tenant_id=a.tenant_id AND sub.institution_id=a.institution_id AND sub.subscription_id=a.subscription_id INNER JOIN stu_students st ON st.tenant_id=a.tenant_id AND st.student_id=a.student_id WHERE a.tenant_id=? AND a.institution_id=? ORDER BY sess.service_date DESC,a.marked_at DESC LIMIT 500",[$t,$i]);
    $html.='<h2>Meal attendance register</h2><table><tr><th>Date</th><th>Session</th><th>Student</th><th>Subscription</th><th>Attendance</th><th>Marked</th></tr>';
    foreach($attendance as $a){$studentName=trim($a['first_name'].' '.($a['middle_name']??'').' '.($a['last_name']??''));$html.='<tr><td>'.$this->e($a['service_date']).'</td><td>'.$this->e($a['session_name'].' — '.ucfirst($a['meal_slot'])).'</td><td>'.$this->e($a['student_number'].' — '.$studentName).'</td><td>'.$this->e($a['subscription_number']).'</td><td>'.$this->e(ucfirst($a['attendance_status'])).'</td><td>'.$this->e($a['marked_at']).'</td></tr>';}
    if(!$attendance)$html.='<tr><td colspan="6">No meal attendance recorded.</td></tr>';
    $html.='</table>';
   }
  }
  return $this->page($html,$c);
 }
 public function reports(Request $r):Response {
  $scope=$this->scope($r,'canteen.view');if($scope instanceof Response)return $scope;[$u,$c]=$scope;
  $from=$this->input($r,'from_date');$to=$this->input($r,'to_date');
  if($from==='')$from=gmdate('Y-m-01');if($to==='')$to=gmdate('Y-m-d');
  $fromDate=\DateTimeImmutable::createFromFormat('!Y-m-d',$from);$toDate=\DateTimeImmutable::createFromFormat('!Y-m-d',$to);
  if(!$fromDate||$fromDate->format('Y-m-d')!==$from||!$toDate||$toDate->format('Y-m-d')!==$to||$to<$from)return Response::html('Enter a valid date range.',422);
  $tenant=$u->tenantId;$institution=(int)$c->institutionId;
  $daily=$this->rows("SELECT sess.service_date,SUM(CASE WHEN o.order_status<>'cancelled' THEN 1 ELSE 0 END) AS order_count,
      SUM(CASE WHEN o.order_status='cancelled' THEN 1 ELSE 0 END) AS cancelled_count,
      COALESCE(SUM(CASE WHEN o.order_status<>'cancelled' THEN o.total_amount ELSE 0 END),0) AS sales_amount,
      COALESCE(SUM(CASE WHEN o.order_status<>'cancelled' THEN COALESCE(paid.paid_amount,0) ELSE 0 END),0) AS paid_amount
    FROM can_meal_sessions sess
    INNER JOIN can_orders o ON o.tenant_id=sess.tenant_id AND o.institution_id=sess.institution_id AND o.session_id=sess.session_id
    LEFT JOIN (SELECT a.tenant_id,a.institution_id,a.order_id,SUM(a.allocated_amount-COALESCE((SELECT SUM(rf.amount) FROM fin_refunds rf WHERE rf.tenant_id=a.tenant_id AND rf.institution_id=a.institution_id AND rf.payment_id=a.payment_id AND rf.status='processed'),0)) AS paid_amount
      FROM can_order_payment_allocations a INNER JOIN fin_payments p ON p.tenant_id=a.tenant_id AND p.institution_id=a.institution_id AND p.payment_id=a.payment_id AND p.status='posted'
      GROUP BY a.tenant_id,a.institution_id,a.order_id) paid ON paid.tenant_id=o.tenant_id AND paid.institution_id=o.institution_id AND paid.order_id=o.order_id
    WHERE sess.tenant_id=? AND sess.institution_id=? AND sess.service_date BETWEEN ? AND ?
    GROUP BY sess.service_date ORDER BY sess.service_date",[$tenant,$institution,$from,$to]);
  $payments=$this->rows("SELECT p.paid_at,p.payment_number,p.amount,COALESCE((SELECT SUM(rf.amount) FROM fin_refunds rf WHERE rf.tenant_id=p.tenant_id AND rf.institution_id=p.institution_id AND rf.payment_id=p.payment_id AND rf.status='processed'),0.00) AS refunded_amount,m.method_name,r.receipt_number,r.status AS receipt_status,
      o.order_number,sess.service_date
    FROM can_order_payment_allocations a
    INNER JOIN fin_payments p ON p.tenant_id=a.tenant_id AND p.institution_id=a.institution_id AND p.payment_id=a.payment_id AND p.status='posted'
    INNER JOIN fin_payment_methods m ON m.tenant_id=p.tenant_id AND m.institution_id=p.institution_id AND m.payment_method_id=p.payment_method_id
    INNER JOIN can_orders o ON o.tenant_id=a.tenant_id AND o.institution_id=a.institution_id AND o.order_id=a.order_id
    INNER JOIN can_meal_sessions sess ON sess.tenant_id=o.tenant_id AND sess.institution_id=o.institution_id AND sess.session_id=o.session_id
    LEFT JOIN fin_receipts r ON r.tenant_id=p.tenant_id AND r.institution_id=p.institution_id AND r.payment_id=p.payment_id
    WHERE a.tenant_id=? AND a.institution_id=? AND DATE(p.paid_at) BETWEEN ? AND ?
    ORDER BY p.paid_at DESC,p.payment_id DESC",[$tenant,$institution,$from,$to]);
  $salesCents=0;$paidCents=0;$orderCount=0;
  $html='<h1>Canteen settlement report</h1><form method="get" action="/canteen/reports"><input type="hidden" name="institution_id" value="'.$institution.'"><label>From <input type="date" name="from_date" value="'.$this->e($from).'" required></label> <label>To <input type="date" name="to_date" value="'.$this->e($to).'" required></label> <button>Apply</button></form>';
  $html.='<h2>Daily order summary</h2><table><tr><th>Service date</th><th>Orders</th><th>Cancelled</th><th>Order value</th><th>Net posted payments</th><th>Outstanding</th></tr>';
  foreach($daily as $day){
    $sales=AccountingPolicy::signedAmountToCents((string)$day['sales_amount']);$paid=AccountingPolicy::signedAmountToCents((string)$day['paid_amount']);
    $salesCents+=$sales;$paidCents+=$paid;$orderCount+=(int)$day['order_count'];
    $html.='<tr><td>'.$this->e($day['service_date']).'</td><td>'.(int)$day['order_count'].'</td><td>'.(int)$day['cancelled_count'].'</td><td>₹'.$this->e(AccountingPolicy::formatCents($sales)).'</td><td>₹'.$this->e(AccountingPolicy::formatCents($paid)).'</td><td>₹'.$this->e(AccountingPolicy::formatCents(max(0,$sales-$paid))).'</td></tr>';
  }
  if($daily===[])$html.='<tr><td colspan="6">No orders in this service-date range.</td></tr>';
  $html.='<tr><th>Total</th><th>'.$orderCount.'</th><th>'.array_sum(array_map(static fn($day)=>(int)$day['cancelled_count'],$daily)).'</th><th>₹'.AccountingPolicy::formatCents($salesCents).'</th><th>₹'.AccountingPolicy::formatCents($paidCents).'</th><th>₹'.AccountingPolicy::formatCents(max(0,$salesCents-$paidCents)).'</th></tr></table>';
  $html.='<h2>Posted payment settlements and receipts</h2><p>Order summary is grouped by service date; the settlement register is filtered independently by payment date. Only posted transactions are included; settlement values are shown net of processed refunds.</p><table><tr><th>Paid at (UTC)</th><th>Payment number</th><th>Receipt</th><th>Receipt status</th><th>Order</th><th>Service date</th><th>Method</th><th>Gross</th><th>Refunded</th><th>Net</th></tr>';
  $paymentCents=0;
  foreach($payments as $payment){
    $amount=AccountingPolicy::signedAmountToCents((string)$payment['amount']);$refunded=AccountingPolicy::signedAmountToCents((string)$payment['refunded_amount']);$net=max(0,$amount-$refunded);$paymentCents+=$net;
    $html.='<tr><td>'.$this->e($payment['paid_at']).'</td><td>'.$this->e($payment['payment_number']).'</td><td>'.$this->e((string)($payment['receipt_number']??'—')).'</td><td>'.$this->e((string)($payment['receipt_status']??'missing')).'</td><td>'.$this->e($payment['order_number']).'</td><td>'.$this->e($payment['service_date']).'</td><td>'.$this->e($payment['method_name']).'</td><td>₹'.$this->e(AccountingPolicy::formatCents($amount)).'</td><td>₹'.$this->e(AccountingPolicy::formatCents($refunded)).'</td><td>₹'.$this->e(AccountingPolicy::formatCents($net)).'</td></tr>';
  }
  if($payments===[])$html.='<tr><td colspan="10">No posted payments in this payment-date range.</td></tr>';
  $html.='<tr><th colspan="9">Posted payment net total</th><th>₹'.AccountingPolicy::formatCents($paymentCents).'</th></tr></table>';
  $html.='<p><a href="/canteen?institution_id='.$institution.'">Back to canteen</a></p>';
  return $this->page($html,$c);
 }
 public function createCategory(Request $r):Response {
  if(!$this->csrf($r))return Response::html('Invalid session token.',419);$s=$this->scope($r,'canteen.catalog.manage');if($s instanceof Response)return $s;[$u,$c]=$s;
  try{$name=$this->required($r,'category_name',120);$q=$this->db->prepare('INSERT INTO can_categories(tenant_id,institution_id,category_name,created_by_user_id) VALUES(?,?,?,?)');$q->execute([$u->tenantId,$c->institutionId,$name,$u->userId]);$id=(int)$this->db->lastInsertId();$this->audit($u->tenantId,$c->institutionId,$u->userId,'canteen.category.created','can_categories',$id);return $this->back($c);}catch(InvalidArgumentException $e){return Response::html($this->e($e->getMessage()),422);}catch(Throwable $e){error_log('Canteen category create failed: '.$e->getMessage());return Response::html('Unable to add category.',409);}
 }
 public function createItem(Request $r):Response {
  if(!$this->csrf($r))return Response::html('Invalid session token.',419);$s=$this->scope($r,'canteen.catalog.manage');if($s instanceof Response)return $s;[$u,$c]=$s;
  try{$name=$this->required($r,'item_name',160);$price=CanteenPolicy::validateItem($name,$this->required($r,'unit_price',20));$desc=$this->optional($r,'description',500);
   $q=$this->db->prepare("INSERT INTO can_items(tenant_id,institution_id,item_name,description,unit_price,created_by_user_id) VALUES(?,?,?,?,?,?)");$q->execute([$u->tenantId,$c->institutionId,$name,$desc,$price,$u->userId]);$id=(int)$this->db->lastInsertId();$this->audit($u->tenantId,$c->institutionId,$u->userId,'canteen.item.created','can_items',$id);return $this->back($c);
  }catch(InvalidArgumentException $e){return Response::html($this->e($e->getMessage()),422);}catch(Throwable $e){error_log('Canteen item create failed: '.$e->getMessage());return Response::html('Unable to add menu item.',409);}
 }
 public function createSession(Request $r):Response {
  if(!$this->csrf($r))return Response::html('Invalid session token.',419);$s=$this->scope($r,'canteen.sessions.manage');if($s instanceof Response)return $s;[$u,$c]=$s;
  try{$name=$this->required($r,'session_name',100);$slot=CanteenPolicy::validateMealSlot($this->input($r,'meal_slot'));$date=$this->required($r,'service_date',10);$start=$this->required($r,'starts_at',5);$end=$this->required($r,'ends_at',5);CanteenPolicy::validateSession($name,$date,$start,$end);
   $q=$this->db->prepare("INSERT INTO can_meal_sessions(tenant_id,institution_id,session_name,meal_slot,service_date,starts_at,ends_at,created_by_user_id) VALUES(?,?,?,?,?,?,?,?)");$q->execute([$u->tenantId,$c->institutionId,$name,$slot,$date,$start,$end,$u->userId]);$id=(int)$this->db->lastInsertId();$this->audit($u->tenantId,$c->institutionId,$u->userId,'canteen.session.created','can_meal_sessions',$id);return $this->back($c);
  }catch(InvalidArgumentException $e){return Response::html($this->e($e->getMessage()),422);}catch(Throwable $e){error_log('Canteen session create failed: '.$e->getMessage());return Response::html('Unable to create meal session.',409);}
 }
 public function sessionStatus(Request $r):Response {
  if(!$this->csrf($r))return Response::html('Invalid session token.',419);$s=$this->scope($r,'canteen.sessions.manage');if($s instanceof Response)return $s;[$u,$c]=$s;
  $id=$this->id($r,'session_id');$next=$this->input($r,'status');if(!in_array($next,['open','closed','cancelled'],true))return Response::html('Invalid meal session status.',422);
  $q=$this->db->prepare('SELECT status FROM can_meal_sessions WHERE tenant_id=? AND institution_id=? AND session_id=?');$q->execute([$u->tenantId,$c->institutionId,$id]);$current=$q->fetchColumn();
  if($current===false||!in_array([$current,$next],[['scheduled','open'],['scheduled','cancelled'],['open','closed']],true))return Response::html('Invalid meal session transition.',422);
  $q=$this->db->prepare('UPDATE can_meal_sessions SET status=? WHERE tenant_id=? AND institution_id=? AND session_id=?');$q->execute([$next,$u->tenantId,$c->institutionId,$id]);$this->audit($u->tenantId,$c->institutionId,$u->userId,'canteen.session.'.$next,'can_meal_sessions',$id);return $this->back($c);
 }
 public function createOrder(Request $r):Response {
  if(!$this->csrf($r))return Response::html('Invalid session token.',419);$s=$this->scope($r,'canteen.orders.create');if($s instanceof Response)return $s;[$u,$c]=$s;
  try{$session=$this->id($r,'session_id');$item=$this->id($r,'item_id');$qty=$this->id($r,'quantity');CanteenPolicy::validateQuantity($qty);$customer=$this->optional($r,'customer_label',150);
   $this->db->beginTransaction();$q=$this->db->prepare("SELECT session_name,service_date FROM can_meal_sessions WHERE tenant_id=? AND institution_id=? AND session_id=? AND status='open' FOR UPDATE");$q->execute([$u->tenantId,$c->institutionId,$session]);$meal=$q->fetch(PDO::FETCH_ASSOC);if(!$meal)throw new InvalidArgumentException('Select an open meal session.');
   $q=$this->db->prepare("SELECT item_name,unit_price FROM can_items WHERE tenant_id=? AND institution_id=? AND item_id=? AND status='active' FOR UPDATE");$q->execute([$u->tenantId,$c->institutionId,$item]);$v=$q->fetch(PDO::FETCH_ASSOC);if(!$v)throw new InvalidArgumentException('Select an active menu item.');
   $total=number_format((float)$v['unit_price']*$qty,2,'.','');$number='CAN-'.gmdate('YmdHis').'-'.bin2hex(random_bytes(3));
   $q=$this->db->prepare("INSERT INTO can_orders(tenant_id,institution_id,session_id,order_number,customer_label,total_amount,created_by_user_id) VALUES(?,?,?,?,?,?,?)");$q->execute([$u->tenantId,$c->institutionId,$session,$number,$customer,$total,$u->userId]);$order=(int)$this->db->lastInsertId();
   $q=$this->db->prepare("INSERT INTO can_order_lines(tenant_id,institution_id,order_id,item_id,item_name_snapshot,quantity,unit_price) VALUES(?,?,?,?,?,?,?)");$q->execute([$u->tenantId,$c->institutionId,$order,$item,$v['item_name'],$qty,$v['unit_price']]);
   $this->audit($u->tenantId,$c->institutionId,$u->userId,'canteen.order.placed','can_orders',$order);if((float)$total>0)AccountingSourcePoster::record($this->db,$u->tenantId,(int)$c->institutionId,$u->userId,'canteen_order_sale',$order,(string)$meal['service_date'],'Canteen order '.$number,$total,'INR');$this->db->commit();return $this->back($c);
  }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Canteen order failed: '.$e->getMessage());return Response::html('Unable to place canteen order.',409);}
 }
 public function fulfilOrder(Request $r):Response {
  if(!$this->csrf($r))return Response::html('Invalid session token.',419);
  $s=$this->scope($r,'canteen.orders.manage');if($s instanceof Response)return $s;[$u,$c]=$s;
  try{
   $orderId=$this->id($r,'order_id');if($orderId<1)throw new InvalidArgumentException('Select a valid canteen order.');
   $this->db->beginTransaction();
   $order=$this->one('SELECT order_id,order_status FROM can_orders WHERE tenant_id=? AND institution_id=? AND order_id=? FOR UPDATE',[$u->tenantId,$c->institutionId,$orderId]);
   if(!$order)throw new InvalidArgumentException('Canteen order not found in this institution.');
   CanteenPolicy::validateOrderTransition((string)$order['order_status'],'fulfilled');
   $q=$this->db->prepare("UPDATE can_orders SET order_status='fulfilled' WHERE tenant_id=? AND institution_id=? AND order_id=? AND order_status='placed'");
   $q->execute([$u->tenantId,$c->institutionId,$orderId]);
   if($q->rowCount()!==1)throw new InvalidArgumentException('Order status changed; refresh and try again.');
   $this->audit($u->tenantId,$c->institutionId,$u->userId,'canteen.order.fulfilled','can_orders',$orderId);
   $this->db->commit();return $this->back($c);
  }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
  catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Canteen order fulfilment failed: '.$e->getMessage());return Response::html('Unable to fulfil canteen order.',409);}
 }
 public function recordOrderPayment(Request $r):Response {
  if(!$this->csrf($r))return Response::html('Invalid session token.',419);
  $s=$this->scope($r,'canteen.orders.manage');if($s instanceof Response)return $s;[$u,$c]=$s;
  try{
   $orderId=$this->id($r,'order_id');$methodId=$this->id($r,'payment_method_id');$amountRaw=$this->required($r,'amount',20);$reference=$this->optional($r,'reference',190);
   $this->db->beginTransaction();
   $order=$this->one("SELECT order_id,order_number,total_amount,order_status FROM can_orders WHERE tenant_id=? AND institution_id=? AND order_id=? FOR UPDATE",[$u->tenantId,$c->institutionId,$orderId]);
   if(!$order||$order['order_status']==='cancelled')throw new InvalidArgumentException('Active canteen order not found.');
   $paid=$this->one("SELECT COALESCE(SUM(a.allocated_amount-COALESCE((SELECT SUM(rf.amount) FROM fin_refunds rf WHERE rf.tenant_id=a.tenant_id AND rf.institution_id=a.institution_id AND rf.payment_id=a.payment_id AND rf.status='processed'),0)),0) AS total FROM can_order_payment_allocations a INNER JOIN fin_payments p ON p.tenant_id=a.tenant_id AND p.institution_id=a.institution_id AND p.payment_id=a.payment_id WHERE a.tenant_id=? AND a.institution_id=? AND a.order_id=? AND p.status='posted'",[$u->tenantId,$c->institutionId,$orderId]);
   $outstanding=(int)round((float)$order['total_amount']*100)-(int)round((float)$paid['total']*100);
   $amount=CanteenPaymentPolicy::validateAmount($amountRaw,$outstanding);
   $method=$this->one('SELECT payment_method_id,requires_reference FROM fin_payment_methods WHERE tenant_id=? AND institution_id=? AND payment_method_id=? AND is_active=1',[$u->tenantId,$c->institutionId,$methodId]);
   if(!$method)throw new InvalidArgumentException('Select an active payment method.');
   if((int)$method['requires_reference']===1&&$reference===null)throw new InvalidArgumentException('This payment method requires a transaction reference.');
   $number='CANP-'.gmdate('Ymd').'-'.strtoupper(bin2hex(random_bytes(4)));
   $q=$this->db->prepare("INSERT INTO fin_payments(tenant_id,institution_id,payment_method_id,payment_number,external_transaction_reference,amount,currency_code,status,paid_at,received_by_user_id,notes) VALUES(?,?,?,?,?,?,'INR','posted',UTC_TIMESTAMP(6),?,'Canteen order settlement')");
   $q->execute([$u->tenantId,$c->institutionId,$methodId,$number,$reference,$amount,$u->userId]);$paymentId=(int)$this->db->lastInsertId();
   $q=$this->db->prepare('INSERT INTO can_order_payment_allocations(tenant_id,institution_id,order_id,payment_id,allocated_amount) VALUES(?,?,?,?,?)');
   $q->execute([$u->tenantId,$c->institutionId,$orderId,$paymentId,$amount]);
   $receipt='CANR-'.gmdate('Ymd').'-'.strtoupper(bin2hex(random_bytes(4)));
   $q=$this->db->prepare("INSERT INTO fin_receipts(tenant_id,institution_id,payment_id,receipt_number,issued_by_user_id) VALUES(?,?,?,?,?)");
   $q->execute([$u->tenantId,$c->institutionId,$paymentId,$receipt,$u->userId]);
   $this->audit($u->tenantId,$c->institutionId,$u->userId,'canteen.order.payment.posted','fin_payments',$paymentId);
   AccountingSourcePoster::record($this->db,$u->tenantId,(int)$c->institutionId,$u->userId,'canteen_order_payment',$paymentId,gmdate('Y-m-d'),'Canteen order settlement '.$order['order_number'].' / '.$number,$amount,'INR');
   $this->db->commit();return $this->back($c);
  }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
  catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Canteen payment failed: '.$e->getMessage());return Response::html('Unable to record canteen order payment.',409);}
 }
 public function createSubscription(Request $r):Response {
  if(!$this->csrf($r))return Response::html('Invalid session token.',419);
  $s=$this->scope($r,'canteen.subscriptions.manage');if($s instanceof Response)return $s;[$u,$c]=$s;
  try{
   $enrollmentId=$this->id($r,'enrollment_id');if($enrollmentId<1)throw new InvalidArgumentException('Select a valid active student enrollment.');
   $valid=CanteenPolicy::validateSubscription($this->input($r,'meal_slot'),$this->required($r,'valid_from',10),$this->required($r,'valid_until',10));
   $this->db->beginTransaction();
   $enrollment=$this->one("SELECT e.enrollment_id,e.student_id FROM stu_student_enrollments e INNER JOIN stu_students s ON s.tenant_id=e.tenant_id AND s.student_id=e.student_id WHERE e.tenant_id=? AND e.institution_id=? AND e.enrollment_id=? AND e.status='active' AND s.status='active' AND s.deleted_at IS NULL FOR UPDATE",[$u->tenantId,$c->institutionId,$enrollmentId]);
   if(!$enrollment)throw new InvalidArgumentException('An active student enrollment in this institution is required.');
   $overlap=$this->one("SELECT subscription_id FROM can_meal_subscriptions WHERE tenant_id=? AND institution_id=? AND enrollment_id=? AND meal_slot=? AND status='active' AND valid_from<=? AND valid_until>=? LIMIT 1 FOR UPDATE",[$u->tenantId,$c->institutionId,$enrollmentId,$valid['meal_slot'],$valid['valid_until'],$valid['valid_from']]);
   if($overlap)throw new InvalidArgumentException('An active subscription already covers part of this date range for that meal.');
   $number='MEAL-'.gmdate('Ymd').'-'.strtoupper(bin2hex(random_bytes(4)));
   $q=$this->db->prepare('INSERT INTO can_meal_subscriptions(tenant_id,institution_id,enrollment_id,student_id,subscription_number,meal_slot,valid_from,valid_until,created_by_user_id) VALUES(?,?,?,?,?,?,?,?,?)');
   $q->execute([$u->tenantId,$c->institutionId,$enrollmentId,(int)$enrollment['student_id'],$number,$valid['meal_slot'],$valid['valid_from'],$valid['valid_until'],$u->userId]);
   $id=(int)$this->db->lastInsertId();$this->audit($u->tenantId,$c->institutionId,$u->userId,'canteen.subscription.created','can_meal_subscriptions',$id);
   $this->db->commit();return $this->back($c);
  }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
  catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Canteen subscription create failed: '.$e->getMessage());return Response::html('Unable to create meal subscription.',409);}
 }
 public function subscriptionStatus(Request $r):Response {
  if(!$this->csrf($r))return Response::html('Invalid session token.',419);
  $s=$this->scope($r,'canteen.subscriptions.manage');if($s instanceof Response)return $s;[$u,$c]=$s;
  try{
   $id=$this->id($r,'subscription_id');$next=$this->input($r,'status');if($id<1)throw new InvalidArgumentException('Select a valid subscription.');
   $this->db->beginTransaction();
   $sub=$this->one('SELECT subscription_id,status,meal_slot,enrollment_id,valid_from,valid_until FROM can_meal_subscriptions WHERE tenant_id=? AND institution_id=? AND subscription_id=? FOR UPDATE',[$u->tenantId,$c->institutionId,$id]);
   if(!$sub)throw new InvalidArgumentException('Meal subscription not found.');
   CanteenPolicy::validateSubscriptionStatus((string)$sub['status'],$next);
   if($next==='active'){
    $enrollment=$this->one("SELECT enrollment_id FROM stu_student_enrollments WHERE tenant_id=? AND institution_id=? AND enrollment_id=? AND status='active' FOR UPDATE",[$u->tenantId,$c->institutionId,(int)$sub['enrollment_id']]);
    if(!$enrollment)throw new InvalidArgumentException('Only subscriptions for an active enrollment can be reactivated.');
    $overlap=$this->one("SELECT subscription_id FROM can_meal_subscriptions WHERE tenant_id=? AND institution_id=? AND enrollment_id=? AND meal_slot=? AND status='active' AND valid_from<=? AND valid_until>=? AND subscription_id<>? LIMIT 1 FOR UPDATE",[$u->tenantId,$c->institutionId,(int)$sub['enrollment_id'],$sub['meal_slot'],$sub['valid_until'],$sub['valid_from'],$id]);
    if($overlap)throw new InvalidArgumentException('Another active subscription already covers part of this date range for that meal.');
   }
   $q=$this->db->prepare('UPDATE can_meal_subscriptions SET status=? WHERE tenant_id=? AND institution_id=? AND subscription_id=?');
   $q->execute([$next,$u->tenantId,$c->institutionId,$id]);
   $this->audit($u->tenantId,$c->institutionId,$u->userId,'canteen.subscription.'.$next,'can_meal_subscriptions',$id);
   $this->db->commit();return $this->back($c);
  }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
  catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Canteen subscription status failed: '.$e->getMessage());return Response::html('Unable to update meal subscription.',409);}
 }
 public function markMealAttendance(Request $r):Response {
  if(!$this->csrf($r))return Response::html('Invalid session token.',419);
  $s=$this->scope($r,'canteen.attendance.manage');if($s instanceof Response)return $s;[$u,$c]=$s;
  try{
   $sessionId=$this->id($r,'session_id');$subscriptionId=$this->id($r,'subscription_id');
   if($sessionId<1||$subscriptionId<1)throw new InvalidArgumentException('Select a valid meal session and subscription.');
   $status=CanteenPolicy::validateAttendance($this->input($r,'attendance_status'));
   $this->db->beginTransaction();
   $session=$this->one('SELECT session_id,service_date,meal_slot,status FROM can_meal_sessions WHERE tenant_id=? AND institution_id=? AND session_id=? FOR UPDATE',[$u->tenantId,$c->institutionId,$sessionId]);
   if(!$session||!in_array($session['status'],['open','closed'],true))throw new InvalidArgumentException('Attendance can only be recorded for an open or closed meal session.');
   $sub=$this->one("SELECT sub.subscription_id,sub.enrollment_id,sub.student_id,sub.meal_slot,sub.valid_from,sub.valid_until,sub.status,e.status AS enrollment_status FROM can_meal_subscriptions sub INNER JOIN stu_student_enrollments e ON e.tenant_id=sub.tenant_id AND e.institution_id=sub.institution_id AND e.enrollment_id=sub.enrollment_id AND e.student_id=sub.student_id WHERE sub.tenant_id=? AND sub.institution_id=? AND sub.subscription_id=? FOR UPDATE",[$u->tenantId,$c->institutionId,$subscriptionId]);
   if(!$sub||$sub['status']!=='active'||$sub['enrollment_status']!=='active'||$sub['meal_slot']!==$session['meal_slot']||$session['service_date']<$sub['valid_from']||$session['service_date']>$sub['valid_until'])throw new InvalidArgumentException('This student does not have an active subscription for the selected meal session date and slot.');
   $existing=$this->one('SELECT attendance_id,attendance_status FROM can_meal_attendance WHERE tenant_id=? AND institution_id=? AND session_id=? AND subscription_id=? FOR UPDATE',[$u->tenantId,$c->institutionId,$sessionId,$subscriptionId]);
   if($existing){
    $q=$this->db->prepare('UPDATE can_meal_attendance SET attendance_status=?,marked_by_user_id=?,marked_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND attendance_id=?');
    $q->execute([$status,$u->userId,$u->tenantId,$c->institutionId,(int)$existing['attendance_id']]);$attendanceId=(int)$existing['attendance_id'];$event='canteen.attendance.updated';
   }else{
    $q=$this->db->prepare('INSERT INTO can_meal_attendance(tenant_id,institution_id,session_id,subscription_id,enrollment_id,student_id,attendance_status,marked_by_user_id) VALUES(?,?,?,?,?,?,?,?)');
    $q->execute([$u->tenantId,$c->institutionId,$sessionId,$subscriptionId,(int)$sub['enrollment_id'],(int)$sub['student_id'],$status,$u->userId]);$attendanceId=(int)$this->db->lastInsertId();$event='canteen.attendance.marked';
   }
   $this->audit($u->tenantId,$c->institutionId,$u->userId,$event,'can_meal_attendance',$attendanceId);
   $this->db->commit();return $this->back($c);
  }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
  catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Canteen attendance failed: '.$e->getMessage());return Response::html('Unable to record meal attendance.',409);}
 }
 private function scope(Request $r,string $permission):array|Response{$u=(new AuthenticationGuard($this->db))->user();if(!$u)return Response::redirect('/login');$institution=$this->id($r,'institution_id');if($institution<1)return Response::html('Choose an institution first.',400);try{$c=(new TenantContextResolver($this->db))->forInstitution($u,$institution);if(!(new AuthorizationService($this->db))->allows($u,$permission,$c))return Response::html('You do not have permission to access canteen management.',403);}catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}return [$u,$c];}
 private function allows($u,TenantContext $c,string $p):bool{return (new AuthorizationService($this->db))->allows($u,$p,$c);}
 private function audit(int $t,int $i,int $u,string $event,string $entity,int $id):void{$q=$this->db->prepare('INSERT INTO sys_audit_logs(tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id) VALUES(?,?,?,?,?,?,?)');$q->execute([$t,$i,$u,$event,'canteen',$entity,(string)$id]);}
 private function rows(string $sql,array $p=[]):array{$q=$this->db->prepare($sql);$q->execute($p);return $q->fetchAll(PDO::FETCH_ASSOC);}
 private function one(string $sql,array $p=[]):?array{$a=$this->rows($sql,$p);return $a[0]??null;}
 private function hidden(TenantContext $c):string{return '<input type="hidden" name="institution_id" value="'.(int)$c->institutionId.'"><input type="hidden" name="csrf_token" value="'.$this->e(CsrfTokenManager::token()).'">';}
 private function input(Request $r,string $k):string{$v=$r->input($k,'');return is_scalar($v)?trim((string)$v):'';}
 private function id(Request $r,string $k):int{$v=$r->input($k,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
 private function required(Request $r,string $k,int $max):string{$v=$this->input($r,$k);if($v===''||mb_strlen($v)>$max)throw new InvalidArgumentException('A required field is missing or too long: '.$k);return $v;}
 private function optional(Request $r,string $k,int $max):?string{$v=$this->input($r,$k);if(mb_strlen($v)>$max)throw new InvalidArgumentException('Field is too long: '.$k);return $v===''?null:$v;}
 private function csrf(Request $r):bool{return CsrfTokenManager::isValid($this->input($r,'csrf_token'));}
 private function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
 private function back(TenantContext $c):Response{return Response::redirect('/canteen?institution_id='.(int)$c->institutionId);}
 private function page(string $body,TenantContext $c):Response{return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Canteen & mess</title></head><body><main><p><a href="/dashboard">Dashboard</a> · <a href="/canteen?institution_id='.(int)$c->institutionId.'">Canteen &amp; mess</a></p>'.$body.'</main></body></html>');}
}
