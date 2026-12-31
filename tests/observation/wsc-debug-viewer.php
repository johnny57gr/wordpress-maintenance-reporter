<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !in_array($argv[1] ?? '', ['82', '83'], true)) { exit(2); }
$repo = dirname(__DIR__, 2); $qaKey = $argv[1];
define('WP_ADMIN', true); $_SERVER['HTTP_HOST'] = 'localhost:' . ($qaKey === '82' ? '8120' : '8121');
require $repo . '/.cache/f12/site' . $qaKey . '/wp-load.php';
if (DB_NAME !== 'mr_f12_' . $qaKey . '_20261231' || realpath(ABSPATH) !== realpath($repo . '/.cache/f12/site' . $qaKey)) { throw new RuntimeException('Scope refused'); }
require $repo . '/tests/m21/Suite.php';
use JPTC\MaintenanceReporter\{Bootstrap, BackupFiles as F, CompatibleBackup as C, CompatibleState as S, CompatibleFailure as D};
Bootstrap::load(); wp_set_current_user(get_user_by('login', 'mr_rc8_admin')->ID);
add_filter('pre_http_request', static fn() => new WP_Error('targeted_qa_network_disabled'), 999);
if (S::read() !== null) { throw new RuntimeException('Existing checkpoint'); }
$suite = new Suite(); $original = $GLOBALS['wp_cache_debug_log'] ?? null;
$log = 'aa30fb3780e089a47c5640dbe34ea37a.php'; $name = 'wp-content/cache/view_' . $log;
$GLOBALS['wp_cache_debug_log'] = $log;
$policy = (new F())->compatibleCachePolicy();
$omit = new ReflectionMethod(F::class, 'omitCache');
$suite->test('Only the configured viewer is omitted; neighboring PHP and other viewers are retained', function() use ($suite,$policy,$omit,$name) {
    $files = new F($policy);
    $suite->check($omit->invoke($files, $name, false));
    foreach (['wp-content/cache/custom.php','wp-content/cache/view_' . str_repeat('b',32) . '.php','wp-content/cache/' . basename($name) . '.bak','wp-content/uploads/' . basename($name)] as $other) { $suite->check(!$omit->invoke($files,$other,false)); }
    $suite->check(!$omit->invoke($files,$name,true));
});
$suite->test('Malformed and non-string configured basenames cannot add a viewer exclusion', function() use ($suite,$policy,$log) {
    foreach (['../'.$log,'sub/'.$log,'sub\\'.$log,$log."\n",str_repeat('a',32).'.php.extra','custom.php','',null,[],42] as $bad) {
        $GLOBALS['wp_cache_debug_log'] = $bad;
        $suite->check(count((new F())->compatibleCachePolicy()) === count($policy)-1);
    }
    $GLOBALS['wp_cache_debug_log'] = $log;
});
$suite->test('Inactive WSC and custom cache location retain the viewer', function() use ($suite,$name,$omit) {
    $inactive = static fn() => [];
    add_filter('pre_option_active_plugins',$inactive);
    try { $suite->check(!$omit->invoke(new F((new F())->compatibleCachePolicy()),$name,false)); }
    finally { remove_filter('pre_option_active_plugins',$inactive); }
    $path = $GLOBALS['cache_path']; $GLOBALS['cache_path'] = WP_CONTENT_DIR . '/custom-cache/';
    try { $suite->check(!$omit->invoke(new F((new F())->compatibleCachePolicy()),$name,false)); }
    finally { $GLOBALS['cache_path'] = $path; }
});
$suite->test('Frozen job policy survives a configured-name change; legacy policy stays strict', function() use ($suite,$name,$omit,$log) {
    $v=C::dispatch('create',['type'=>'files']);
    try {
        $before=S::read(); $GLOBALS['wp_cache_debug_log']=str_repeat('b',32).'.php';
        $after=S::read(); $suite->check($after['inventory']['cache_policy']===$before['inventory']['cache_policy']);
        $suite->check($omit->invoke(new F($after['inventory']['cache_policy']),$name,false));
        $suite->check(!$omit->invoke(new F([]),$name,false));
        $suite->check(C::dispatch('status',['id'=>$v['id']])['cache_exclusions']===$v['cache_exclusions']);
    } finally { C::dispatch('cancel',['id'=>$v['id']]); $GLOBALS['wp_cache_debug_log']=$log; }
});
foreach (['metadata','content'] as $mode) {
    $suite->test('Other cache PHP '.$mode.' change still fails with RC8.3 diagnostics',function() use ($suite,$mode) {
        $name='wp-content/cache/rc84-protected.php'; $path=ABSPATH.$name;
        if(file_exists($path)){throw new RuntimeException('Fixture collision');}
        file_put_contents($path,'original'); clearstatcache(); $stat=stat($path);
        $v=C::dispatch('create',['type'=>'files']);
        try {
            $j=S::read(); $j['phase']='transfer'; $j['inventory']['entries']=[[$name,F::identity($stat)]];
            $j['inventory']['queue']=[]; $j['inventory']['directories']=[]; S::save($j);
            $part=C::dispatch('part',['id'=>$v['id']]); C::dispatch('ack',['id'=>$v['id'],'seq'=>$part['receipt']['seq'],'sha256'=>$part['receipt']['sha256']]);
            if($mode==='metadata'){touch($path,$stat['mtime']+600);}else{file_put_contents($path,'modified');touch($path,$stat['mtime']);}
            clearstatcache(); $diagnostic=null;
            try { C::dispatch('check',['id'=>$v['id']]); } catch(D $e) { $diagnostic=$e->diagnostic; }
            $suite->check($diagnostic!==null && $diagnostic['code']==='SOURCE_CHANGED' && $diagnostic['path']===$name && $diagnostic['stage']==='Verification');
            $suite->check($diagnostic['check']===($mode==='metadata'?'file_identity_before_read':'range_sha256'));
            $suite->check(C::dispatch('status',['id'=>$v['id']])['diagnostic']===$diagnostic);
        } finally { C::dispatch('cancel',['id'=>$v['id']]); unlink($path); }
    });
}
$GLOBALS['wp_cache_debug_log']=$original;
$suite->finish();
