<?php
require_once __DIR__ . '/../config/app.php';
final class MicrosoftSSO {
    private const AUTHORITY = 'https://login.microsoftonline.com/common/oauth2/v2.0';
    private const LOGIN_HOST = 'https://login.microsoftonline.com/';
    private const REDIRECT = '/modules/module1-auth/microsoft-callback.php';
    public static function callback(): string { return BASE_URL . self::REDIRECT; }
    private static function configured(): void {
        if (!MS_CLIENT_ID || !MS_CLIENT_SECRET || !preg_match('~^(https://[^/]+|http://(?:localhost|127\.0\.0\.1)(?::[0-9]+)?)(?:/|$)~i', BASE_URL)) {
            throw new RuntimeException('Microsoft login is not configured. Contact the system administrator.');
        }
    }
    private static function http(string $url, ?array $post=null): array {
        if (!function_exists('curl_init')) throw new RuntimeException('PHP cURL extension is required.');
        $ch=curl_init($url);
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>18,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
        if($post!==null) curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query($post),CURLOPT_HTTPHEADER=>['Content-Type: application/x-www-form-urlencoded']]);
        $result=curl_exec($ch); $status=curl_getinfo($ch,CURLINFO_HTTP_CODE); $error=curl_error($ch); curl_close($ch);
        if($result===false || $status!==200) { error_log('Microsoft authentication HTTP failure: '. $status .' '.$error); throw new RuntimeException('Microsoft authentication service could not be reached.'); }
        $json=json_decode($result,true); if(!is_array($json)) throw new RuntimeException('Unexpected Microsoft response.'); return $json;
    }
    private static function b64(string $data): string { return rtrim(strtr(base64_encode($data),'+/','-_'),'='); }
    private static function decode(string $data): string|false { return base64_decode(strtr($data,'-_','+/'),true); }
    public static function begin(): never {
        self::configured();
        $state=self::b64(random_bytes(32)); $nonce=self::b64(random_bytes(32)); $verifier=self::b64(random_bytes(32));
        $_SESSION['ms_oauth']=['state'=>$state,'nonce'=>$nonce,'verifier'=>$verifier,'at'=>time()];
        $params=['client_id'=>MS_CLIENT_ID,'response_type'=>'code','redirect_uri'=>self::callback(),'response_mode'=>'query','scope'=>'openid profile email','state'=>$state,'nonce'=>$nonce,'code_challenge'=>self::b64(hash('sha256',$verifier,true)),'code_challenge_method'=>'S256','prompt'=>'select_account'];
        header('Location: '.self::AUTHORITY.'/authorize?'.http_build_query($params)); exit;
    }
    public static function finish(): array {
        self::configured();
        $pending=$_SESSION['ms_oauth']??null;
        unset($_SESSION['ms_oauth']);
        if(!is_array($pending)||time()-($pending['at']??0)>600||!isset($_GET['state'])||!is_string($_GET['state'])||!hash_equals($pending['state'],$_GET['state'])) throw new RuntimeException('Sign-in session expired. Please try again.');
        if(!isset($_GET['code'])||!is_string($_GET['code'])) throw new RuntimeException('Microsoft did not return a sign-in code.');
        $data=self::http(self::AUTHORITY.'/token',['client_id'=>MS_CLIENT_ID,'client_secret'=>MS_CLIENT_SECRET,'grant_type'=>'authorization_code','code'=>$_GET['code'],'redirect_uri'=>self::callback(),'code_verifier'=>$pending['verifier']]);
        $jwt=$data['id_token']??''; $parts=explode('.',$jwt);
        if(count($parts)!==3) throw new RuntimeException('Invalid identity token.');
        $header=json_decode(self::decode($parts[0])?:'',true); $claims=json_decode(self::decode($parts[1])?:'',true);
        if(!is_array($header)||!is_array($claims)||($header['alg']??'')!=='RS256'||empty($header['kid'])) throw new RuntimeException('Unsupported identity token.');
        $tid=$claims['tid']??'';
        if(!preg_match('/^[a-f0-9-]{36}$/i',$tid) || ($claims['iss']??'')!==self::LOGIN_HOST.$tid.'/v2.0') throw new RuntimeException('Invalid Microsoft token issuer.');
        if(($claims['aud']??'')!==MS_CLIENT_ID||!isset($claims['nonce'])||!hash_equals($pending['nonce'],(string)$claims['nonce'])||($claims['exp']??0)<time()||($claims['nbf']??0)>time()+60||($claims['iat']??0)>time()+60) throw new RuntimeException('Microsoft identity token verification failed.');
        $keys=self::http(self::LOGIN_HOST.$tid.'/discovery/v2.0/keys'); $verified=false;
        foreach($keys['keys']??[] as $key) {
            if(($key['kid']??'')!==$header['kid']||($key['kty']??'')!=='RSA'||empty($key['x5c'][0])) continue;
            if(isset($key['issuer'])&&str_replace('{tenantid}',$tid,$key['issuer'])!==$claims['iss']) continue;
            $cert="-----BEGIN CERTIFICATE-----\n".chunk_split($key['x5c'][0],64,"\n")."-----END CERTIFICATE-----\n";
            $pub=openssl_pkey_get_public($cert);
            if($pub && openssl_verify($parts[0].'.'.$parts[1],self::decode($parts[2])?:'', $pub,OPENSSL_ALGO_SHA256)===1) { $verified=true; break; }
        }
        if(!$verified) throw new RuntimeException('Microsoft identity token signature could not be verified.');
        $subject=(string)($claims['oid']??$claims['sub']??'');
        if($subject===''||strlen($subject)>190) throw new RuntimeException('Microsoft account identifier missing.');
        return ['tenant'=>$tid,'subject'=>$subject,'email'=>strtolower(trim((string)($claims['email']??$claims['preferred_username']??'')))];
    }
}
