<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
$config = require __DIR__ . '/config.php';
function out(array $data, int $code=200): void { http_response_code($code); echo json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); exit; }
function db(): PDO {
  global $config;
  static $pdo=null;
  if ($pdo) return $pdo;
  $d=$config['db'];
  $dsn="mysql:host={$d['host']};port={$d['port']};dbname={$d['name']};charset={$d['charset']}";
  $pdo=new PDO($dsn,$d['user'],$d['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
  return $pdo;
}
function body(): array { $x=json_decode(file_get_contents('php://input'),true); return is_array($x)?$x:[]; }
function midtrans(string $method,string $url,?array $payload=null): array {
  global $config;
  $key=$config['midtrans']['server_key'];
  if (!$key || str_starts_with($key,'ISI_')) throw new RuntimeException('Server Key Midtrans Sandbox belum diisi di config.php');
  $ch=curl_init($url);
  $headers=['Accept: application/json','Content-Type: application/json'];
  curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers,CURLOPT_USERPWD=>$key.':',CURLOPT_TIMEOUT=>30]);
  if ($payload!==null) curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($payload));
  $raw=curl_exec($ch); $err=curl_error($ch); $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
  if ($raw===false) throw new RuntimeException('Koneksi Midtrans gagal: '.$err);
  $data=json_decode($raw,true);
  if ($status<200 || $status>=300) throw new RuntimeException($data['error_messages'][0]??('Midtrans HTTP '.$status));
  return is_array($data)?$data:[];
}
$path=trim($_GET['path']??'','/');
$method=$_SERVER['REQUEST_METHOD']??'GET';
try {
  if ($path==='config' && $method==='GET') {
    out(['clientKey'=>$config['midtrans']['client_key']]);
  }
  if ($path==='pay' && $method==='POST') {
    $in=body(); $name=trim((string)($in['name']??'')); $address=trim((string)($in['address']??'')); $items=$in['items']??[];
    if ($name==='' || !is_array($items) || !count($items)) out(['error'=>'Data pelanggan atau keranjang tidak lengkap'],422);
    $pdo=db(); $clean=[]; $total=0;
    foreach($items as $it) {
      $productName=trim((string)($it['name']??'')); $qty=(float)($it['qty']??0); $price=(int)($it['price']??0);
      if ($productName==='' || $qty<=0 || $price<0) out(['error'=>'Item pesanan tidak valid'],422);
      $sub=(int)round($qty*$price); $total+=$sub; $clean[]=['name'=>$productName,'qty'=>$qty,'price'=>$price,'total'=>$sub];
    }
    if ($total<=0) out(['error'=>'Total pembayaran tidak valid'],422);
    $orderCode='ELVI-'.date('YmdHis').'-'.strtoupper(bin2hex(random_bytes(3)));
    $pdo->beginTransaction();
    $st=$pdo->prepare("INSERT INTO orders(order_code,customer_name,customer_phone,customer_address,total_amount,payment_status) VALUES(?,?,?,?,?,'pending')");
    $st->execute([$orderCode,$name,trim((string)($in['phone']??'')),$address,$total]); $orderId=(int)$pdo->lastInsertId();
    $si=$pdo->prepare("INSERT INTO order_items(order_id,product_name,quantity,unit_price,subtotal) VALUES(?,?,?,?,?)");
    foreach($clean as $it) $si->execute([$orderId,$it['name'],$it['qty'],$it['price'],$it['total']]);
    $pdo->commit();
    $payload=['transaction_details'=>['order_id'=>$orderCode,'gross_amount'=>$total],
      'item_details'=>array_map(fn($i)=>['id'=>substr(md5($i['name']),0,10),'price'=>$i['price'],'quantity'=>(int)ceil($i['qty']),'name'=>substr($i['name'],0,50)],$clean),
      'customer_details'=>['first_name'=>substr($name,0,50),'shipping_address'=>['address'=>substr($address,0,200)]]];
    try {
      $snap=midtrans('POST','https://app.sandbox.midtrans.com/snap/v1/transactions',$payload);
      $up=$pdo->prepare('UPDATE orders SET midtrans_order_id=?, updated_at=NOW() WHERE id=?'); $up->execute([$orderCode,$orderId]);
      out(['token'=>$snap['token']??null,'redirect_url'=>$snap['redirect_url']??null,'orderCode'=>$orderCode]);
    } catch(Throwable $e) {
      $pdo->prepare("UPDATE orders SET payment_status='failed',updated_at=NOW() WHERE id=?")->execute([$orderId]);
      throw $e;
    }
  }
  if (preg_match('#^check/([A-Za-z0-9-]+)$#',$path,$m) && $method==='POST') {
    $code=$m[1]; $status=midtrans('GET','https://api.sandbox.midtrans.com/v2/'.rawurlencode($code).'/status');
    $tx=$status['transaction_status']??'pending'; $fraud=$status['fraud_status']??'accept';
    $mapped= in_array($tx,['capture','settlement'],true) && $fraud==='accept' ? 'paid' : (in_array($tx,['deny','cancel','expire','failure'],true)?'failed':'pending');
    $pdo=db(); $pdo->prepare('UPDATE orders SET payment_status=?,payment_method=?,midtrans_transaction_id=?,updated_at=NOW() WHERE order_code=?')
      ->execute([$mapped,$status['payment_type']??null,$status['transaction_id']??null,$code]);
    out(['status'=>$mapped,'midtrans_status'=>$tx]);
  }
  if ($path==='notification' && $method==='POST') {
    $n=body(); $server=$config['midtrans']['server_key'];
    $expected=hash('sha512',($n['order_id']??'').($n['status_code']??'').($n['gross_amount']??'').$server);
    if (!hash_equals($expected,(string)($n['signature_key']??''))) out(['error'=>'Signature tidak valid'],403);
    $tx=$n['transaction_status']??'pending'; $fraud=$n['fraud_status']??'accept';
    $mapped=in_array($tx,['capture','settlement'],true)&&$fraud==='accept'?'paid':(in_array($tx,['deny','cancel','expire','failure'],true)?'failed':'pending');
    db()->prepare('UPDATE orders SET payment_status=?,payment_method=?,midtrans_transaction_id=?,updated_at=NOW() WHERE order_code=?')
      ->execute([$mapped,$n['payment_type']??null,$n['transaction_id']??null,$n['order_id']??'']);
    out(['received'=>true]);
  }
  if ($path==='orders' && $method==='GET') {
    $rows=db()->query("SELECT o.*, GROUP_CONCAT(CONCAT(oi.product_name,' (',oi.quantity,' kg)') SEPARATOR ', ') AS items_text FROM orders o LEFT JOIN order_items oi ON oi.order_id=o.id GROUP BY o.id ORDER BY o.id DESC LIMIT 200")->fetchAll();
    out(['orders'=>$rows]);
  }
  out(['error'=>'Endpoint tidak ditemukan'],404);
} catch(Throwable $e) { out(['error'=>$e->getMessage()],500); }
