<?php
/**
 * ログインの組織の確かめ（Microsoft 365 の tid）と、台帳の書き込みの守りの検証。
 *   php scripts/check_auth_ledger.php
 * 自分で作った鍵でトークンに署名し、鍵の控え(jwks)を一時フォルダに置いて確かめる。外へは出ない。
 */
$tmp = sys_get_temp_dir() . '/kvgwc_check_' . getmypid();
@mkdir($tmp, 0700, true);
define('KVGWC_DATA_DIR', $tmp);
define('KVGWC_AUTH', 'microsoft');
define('KVGWC_CLIENT_ID', 'cid-test');
define('KVGWC_MS_TENANT', '11111111-2222-3333-4444-555555555555');
define('KVGWC_HD', '');
$root = dirname(__DIR__) . '/public';
require $root . '/kvgwc_core.php';
require $root . '/kvgwc_auth.php';

$ok = 0; $ng = 0;
function t($name, $cond) { global $ok, $ng; if ($cond) { $ok++; } else { $ng++; echo "失敗: $name\n"; } }
function b64u($s) { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }

$key = openssl_pkey_new(array('private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
$d = openssl_pkey_get_details($key);
file_put_contents($tmp . '/jwks_microsoft.json', json_encode(array('keys' => array(array(
    'kid' => 'k1', 'kty' => 'RSA', 'n' => b64u($d['rsa']['n']), 'e' => b64u($d['rsa']['e']))))));
function tok($claims) {
    global $key;
    $h = b64u(json_encode(array('alg' => 'RS256', 'kid' => 'k1')));
    $p = b64u(json_encode($claims));
    openssl_sign("$h.$p", $sig, $key, OPENSSL_ALGO_SHA256);
    return "$h.$p." . b64u($sig);
}
$T = KVGWC_MS_TENANT;
$base = array('aud' => 'cid-test', 'exp' => time() + 600, 'iat' => time(), 'nonce' => 'n1',
              'email' => 'a@example.co.jp', 'tid' => $T, 'iss' => "https://login.microsoftonline.com/$T/v2.0");

list($r) = kv_oidc_verify(tok($base), 'n1');
t('自社のテナントのトークンは通る', $r === true);
$o = $base; $o['tid'] = '99999999-2222-3333-4444-555555555555'; $o['iss'] = "https://login.microsoftonline.com/{$o['tid']}/v2.0";
list($r) = kv_oidc_verify(tok($o), 'n1');
t('よその組織のトークンは通らない', $r === false);
$o = $base; unset($o['tid']);
list($r) = kv_oidc_verify(tok($o), 'n1');
t('tid の無いトークンは通らない', $r === false);
$o = $base; $o['iss'] = 'https://login.microsoftonline.com/99999999-2222-3333-4444-555555555555/v2.0';
list($r) = kv_oidc_verify(tok($o), 'n1');
t('発行者がよその組織なら通らない', $r === false);

// 台帳: 読めない中身を空で上書きしない
file_put_contents(kv_path('users'), '{"users": [ {"id":"u1"');
list($r) = kv_update('users', 'users', function (&$u) { $u[] = array('id' => 'u2'); return true; });
t('壊れた台帳には書かない', $r === false);
t('壊れた台帳の中身はそのまま', file_get_contents(kv_path('users')) === '{"users": [ {"id":"u1"');
@unlink(kv_path('users'));
list($r) = kv_update('users', 'users', function (&$u) { $u[] = array('id' => 'u3'); return true; });
t('台帳が無いときは新しく作る', $r === true && count(kv_load('users', 'users')) === 1);

// 発行したパスワードを URL に載せない
$page = file_get_contents($root . '/kvgwc.php');
t('パスワードを URL に載せない', strpos($page, '&pw=') === false && strpos($page, "\$_GET['pw']") === false);

array_map('unlink', glob($tmp . '/*')); @rmdir($tmp);
echo "================================\n  成功 $ok 件 / 失敗 $ng 件\n================================\n";
exit($ng ? 1 : 0);
