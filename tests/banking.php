<?php
require __DIR__.'/smoke.php';
use App\Models\User;
use Illuminate\Http\Request;
function checkBank($condition, $msg) {
    if (!$condition) throw new RuntimeException($msg);
}
function bankRequest($user,$method,$path,$data=[],$code=200) {
    global $kernel;
    session()->flush();
    auth()->setUser($user);
    $req=Request::create('https://localhost'.$path,$method,$data,[],[],['HTTP_ACCEPT'=>'application/json']);
    $res=$kernel->handle($req);
    echo "TEST $method $path ".$res->getStatusCode().PHP_EOL;
    checkBank($res->getStatusCode()===$code,substr($res->getContent(),0,400));
    $kernel->terminate($req,$res);
    return $res->getContent();
}
$u=User::forceCreate(['name'=>'Demo','email'=>'test@example.com','password'=>'fake','is_active'=>true]);
$v=User::forceCreate(['name'=>'Other','email'=>'other@example.com','password'=>'fake','is_active'=>true]);
$a=$u->paymentAccounts()->create(['label'=>'Test','payee_name'=>'Test','provider'=>'manual','upi_id'=>'demo@bank','credentials'=>['mode'=>'upi_merchant','bank'=>'IndusInd','mcc'=>'0123']]);
$url='/accounts/'.$a->id.'/banking';
bankRequest($u,'GET','/accounts/create');
bankRequest($u,'GET','/accounts');
$bankPage = bankRequest($u,'GET',$url);
checkBank(str_contains($bankPage,'IndusInd UPI Transaction Enquiry API'),'missing option');
checkBank(str_contains($bankPage,'Delete account') && str_contains($bankPage,'Delete &amp; recreate'),'missing account removal controls');
bankRequest($v,'GET',$url,[],403);
$d=['merchant_id'=>'DEMO123','environment'=>'sandbox','interval'=>60,'endpoint'=>'https://bank.example/status'];
bankRequest($v,'POST',$url,['method'=>'enquiry']+$d,403);
bankRequest($u,'POST',$url,['method'=>'reporting','endpoint'=>'http://bank.example']+$d,422);
foreach (['enquiry','webhook','reporting'] as $method) {
    bankRequest($u,'POST',$url,['method'=>$method]+$d,302);
    $a->refresh();
    checkBank($a->credentials['bank_setup']['method']===$method && $a->credential('mcc')==='0123' && !$a->supportsStatusVerification(),'wrong method');
    checkBank(!str_contains($a->getRawOriginal('credentials'),'DEMO123'),'encryption failed');
    checkBank(str_contains(bankRequest($u,'GET',$url),'Reset bank settings'),'missing reset action for saved draft');
    bankRequest($u,'GET','/accounts');
}
bankRequest($u,'POST','/api/webhooks/bank/'.$a->id,['status'=>'paid'],503);
bankRequest($u,'POST',$url,['method'=>'manual'],302);
checkBank(!isset($a->refresh()->credentials['bank_setup']),'draft remains');
bankRequest($v,'POST','/accounts',[
    'label'=>'Shop','payee_name'=>'Shop','provider'=>'upi_merchant','upi_id'=>'shop@bank',
    'acquirer_name'=>'IndusInd','merchant_mcc'=>'0123'
],302);
$new=$v->paymentAccounts()->firstOrFail();
checkBank($new->isMerchantUpi(),'Merchant account not created');
$order=new App\Models\Order();
$order->setRelation('paymentAccount',$new);
$order->order_no='ORD123456';
$order->amount='29.50';
parse_str(parse_url($order->upiIntentUrl(),PHP_URL_QUERY),$params);
checkBank($params['mc']==='0123' && $params['tr']==='ORD123456' && $params['am']==='29.50','QR mismatch');
echo "BANK TEST PASS\n";
