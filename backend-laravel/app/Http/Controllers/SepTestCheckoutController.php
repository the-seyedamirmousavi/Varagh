<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class SepTestCheckoutController extends Controller
{
    private const AMOUNT_IRR = 100000; // 10,000 toman
    private const TOKEN_URL = 'https://sep.shaparak.ir/OnlinePG/OnlinePG';
    private const VERIFY_URL = 'https://sep.shaparak.ir/verifyTxnRandomSessionkey/ipg/VerifyTransaction';

    public function page(): Response
    {
        return response($this->html('پرداخت آزمایشی سامان', '<p>مبلغ آزمایش ۱۰٬۰۰۰ تومان است و از کارت بانکی برداشت واقعی می‌شود.</p>
            <form method="post" action="/admin/sep-test/start"><input type="hidden" name="_token" value="'.e(csrf_token()).'">
            <button>پرداخت ۱۰٬۰۰۰ تومان با سامان</button></form><p><a href="/admin/sep-test/logs">دیدن لاگ پرداخت‌ها</a></p>'),
            200, ['Content-Type'=>'text/html; charset=UTF-8','Cache-Control'=>'no-store']);
    }

    public function start(): Response
    {
        $terminal = (int) config('varagh.sep.terminal');
        abort_unless(config('varagh.sep.enabled') === true && $terminal > 0, 503, 'درگاه سامان در تنظیمات فعال نیست.');
        $id = (string) Str::uuid();
        $reservation = bin2hex(random_bytes(16));
        $callback = url('/v1/test/sep/return');
        $request = ['action'=>'token','TerminalId'=>(string)$terminal,'Amount'=>self::AMOUNT_IRR,
            'ResNum'=>$reservation,'RedirectUrl'=>$callback,'TokenExpiryInMin'=>(int)config('varagh.sep.expiry',20)];
        DB::table('sep_test_transactions')->insert([
            'id'=>$id,'reservation_hash'=>hash('sha256',$reservation),'terminal_id'=>$terminal,
            'amount_irr'=>self::AMOUNT_IRR,'status'=>'TOKEN_REQUESTED','token_request'=>json_encode(
                array_replace($request,['ResNum'=>'[REDACTED]']),JSON_THROW_ON_ERROR),
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        try {
            $response = Http::acceptJson()->connectTimeout(4)->timeout(12)->withoutRedirecting()->post(self::TOKEN_URL,$request);
            $body = $response->json();
            $safe = self::redact(is_array($body) ? $body : ['error'=>'non_json']);
            DB::table('sep_test_transactions')->where('id',$id)->update([
                'token_response'=>json_encode(['httpStatus'=>$response->status(),'body'=>$safe],JSON_THROW_ON_ERROR),
                'status'=>$response->successful() && (int)($body['status'] ?? 0) === 1 ? 'TOKEN_CREATED' : 'TOKEN_FAILED',
                'updated_at'=>now(),
            ]);
            $token = $body['token'] ?? null;
            abort_unless($response->successful() && (int)($body['status'] ?? 0) === 1
                && is_string($token) && preg_match('/\A[A-Za-z0-9_-]{16,128}\z/D',$token), 502, 'سامان توکن پرداخت آزمایشی را نپذیرفت. لاگ پاسخ ذخیره شد.');
        } catch (\Illuminate\Http\Client\ConnectionException $error) {
            DB::table('sep_test_transactions')->where('id',$id)->update([
                'token_response'=>json_encode(['error'=>'connection_timeout'],JSON_THROW_ON_ERROR),
                'status'=>'TOKEN_FAILED','updated_at'=>now(),
            ]);
            abort(502,'اتصال به سامان برقرار نشد. لاگ خطا ذخیره شد.');
        }

        return response('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="referrer" content="origin">
            <p>در حال انتقال به درگاه سامان برای پرداخت واقعی ۱۰٬۰۰۰ تومان…</p>
            <form id="sep" method="post" action="'.self::TOKEN_URL.'"><input type="hidden" name="Token" value="'.e($token).'">
            <button>رفتن به درگاه</button></form><script>document.getElementById("sep").submit()</script>',
            200,['Content-Type'=>'text/html; charset=UTF-8','Cache-Control'=>'no-store','Referrer-Policy'=>'origin']);
    }

    public function returned(Request $request): Response
    {
        $fields = array_change_key_case($request->post(), CASE_LOWER);
        $callback = [];
        foreach (['MID','TerminalId','TerminalNumber','State','Status','RefNum','TraceNo','RRN','Amount'] as $name) {
            $v = $fields[strtolower($name)] ?? null;
            if (is_string($v) && strlen($v) <= 128) $callback[$name] = $v;
        }
        $reservation = $fields['resnum'] ?? null;
        $valid = is_string($reservation) && preg_match('/\A[a-f0-9]{32}\z/iD',$reservation);
        $row = $valid ? DB::table('sep_test_transactions')
            ->where('reservation_hash',hash('sha256',strtolower($reservation)))->first() : null;
        if (!$row) {
            \Illuminate\Support\Facades\Log::warning('SEP test callback unmatched', [
                'reason'=>$valid?'unknown_reservation':'invalid_reservation',
                'fields'=>array_keys($callback),'mid'=>filter_var($callback['MID']??null,FILTER_VALIDATE_INT),
            ]);
            return response($this->html('سفارش پیدا نشد','اطلاعات بازگشت قابل تطبیق نبود. نتیجهٔ بانکی مشخص نیست.'),422);
        }
        $terminal = (int)$row->terminal_id;
        $callback['ResNum']='[REDACTED]';
        $query = DB::table('sep_test_transactions')->where('id',$row->id);
        if (!(clone $query)->where('status','TOKEN_CREATED')->update([
            'callback_request'=>json_encode($callback,JSON_THROW_ON_ERROR),
            'status'=>'VERIFYING','updated_at'=>now(),
        ])) {
            $paid = $query->value('status') === 'PAID';
            return response($this->html($paid?'پرداخت قبلاً تأیید شده':'بازگشت تکراری','نتیجه را در لاگ مدیریت بررسی کنید.'),200,['Cache-Control'=>'no-store']);
        }
        $result = ['httpStatus'=>null,'body'=>null];
        $verified = false;
        $reference = $callback['RefNum'] ?? null;
        $baseValid = ($callback['State'] ?? '') === 'OK'
            && ($callback['Status'] ?? '') === '2'
            && is_string($reference) && preg_match('/\A[A-Za-z0-9+\/=_-]{1,100}\z/D',$reference);
        if ($baseValid) {
            $verifyRequest=['RefNum'=>$reference,'TerminalNumber'=>(int)$terminal];
            try {
                $verify = Http::acceptJson()->connectTimeout(3)->timeout(8)->withoutRedirecting()
                    ->post(self::VERIFY_URL,$verifyRequest);
                $body = $verify->json();
                $result=['httpStatus'=>$verify->status(),'body'=>self::redact(is_array($body)?$body:['error'=>'non_json'])];
                $detail=$body['TransactionDetail']??[];
                $verified=$verify->successful() && ($body['Success']??false)===true
                    && in_array($body['ResultCode']??null,[0,'0'],true) && is_array($detail)
                    && ($detail['RefNum']??null)===$reference
                    && filter_var($detail['TerminalNumber']??null,FILTER_VALIDATE_INT)===$terminal
                    && filter_var($detail['OrginalAmount']??null,FILTER_VALIDATE_INT)===(int)$row->amount_irr
                    && filter_var($detail['AffectiveAmount']??null,FILTER_VALIDATE_INT)===(int)$row->amount_irr;
            } catch (\Illuminate\Http\Client\ConnectionException $error) {
                $result=['error'=>'connection_timeout'];
            }
        }
        if (!$baseValid) $result['skipped']='invalid_state_status_or_reference';
        $status=$verified?'PAID':((($callback['State']??'')==='Canceled' || ($callback['Status']??'')==='-1')?'CANCELLED':'NOT_VERIFIED');
        DB::table('sep_test_transactions')->where('id',$row->id)->update([
            'callback_request'=>json_encode($callback,JSON_THROW_ON_ERROR),
            'verify_request'=>isset($verifyRequest)?json_encode($verifyRequest,JSON_THROW_ON_ERROR):null,
            'verify_response'=>json_encode($result,JSON_THROW_ON_ERROR),'status'=>$status,'updated_at'=>now(),
        ]);
        return response($this->html($verified?'پرداخت تأیید شد':'پرداخت تأیید نشد',
            '<p>'.($verified?'پرداخت آزمایشی با موفقیت تأیید شد.':'پرداخت توسط بررسی سمت سرور تأیید نشد. وضعیت بانکی را پیش از هر تکرار بررسی کنید.').'</p>
            <p><a href="/admin/sep-test/logs">مشاهدهٔ گزارش JSON در مدیریت</a></p>'),
            200,['Content-Type'=>'text/html; charset=UTF-8','Cache-Control'=>'no-store']);
    }

    public function logs(): Response
    {
        $rows=DB::table('sep_test_transactions')->orderByDesc('created_at')->limit(50)->get();
        $json=$rows->map(fn($r)=>['id'=>$r->id,'at'=>$r->created_at,'terminal'=>$r->terminal_id,
            'amountIrr'=>$r->amount_irr,'status'=>$r->status,
            'tokenRequest'=>json_decode($r->token_request,true),'tokenResponse'=>json_decode($r->token_response,true),
            'callback'=>json_decode($r->callback_request,true),'verifyRequest'=>json_decode($r->verify_request,true),
            'verifyResponse'=>json_decode($r->verify_response,true)])->values()->all();
        return response($this->html('لاگ پرداخت‌های آزمایشی SEP','<pre dir="ltr">'.e(json_encode($json,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)).'</pre>'),
            200,['Content-Type'=>'text/html; charset=UTF-8','Cache-Control'=>'no-store']);
    }

    private static function redact(array $data): array
    {
        foreach ($data as $key=>$value) {
            if (preg_match('/token|pan|cardnumber|cvv|password/i',(string)$key)) $data[$key]='[REDACTED]';
            elseif (is_array($value)) $data[$key]=self::redact($value);
        }
        return $data;
    }

    private function html(string $title,string $body): string
    {
        return '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
            <title>'.e($title).'</title><style>body{font:16px system-ui;background:#f2f4f3;margin:0;padding:24px;color:#15201d}
            main{max-width:760px;margin:8vh auto;background:white;padding:28px;border-radius:16px;box-shadow:0 8px 32px #0001}
            button{padding:14px 22px;border:0;border-radius:10px;background:#087e62;color:white;font:inherit;cursor:pointer}
            pre{white-space:pre-wrap;overflow-wrap:anywhere;background:#101923;color:#e1f1ee;padding:16px;border-radius:10px;font-size:13px}
            a{color:#087e62}</style><main><h2>'.e($title).'</h2>'.$body.'</main></html>';
    }
}

