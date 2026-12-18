<?php
declare(strict_types=1);
/* Siavash Video Sharing - PHP 8.2+, no database or external dependencies. */
const MAX_VIDEO = 2147483648;
const CHUNK = 4194304;
$base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/') . '/';
$store = getenv('VIDEO_STORAGE_PATH') ?: dirname(__DIR__, 3) . '/video-library';
foreach ([$store, "$store/videos", "$store/uploads", "$store/limits"] as $d) {
    if (!is_dir($d) && !mkdir($d, 0700, true) && !is_dir($d)) { http_response_code(503); exit('Video storage is unavailable.'); }
}
$configPath = "$store/owner.json";
function read_json(string $p): array { return is_file($p) ? (json_decode((string)file_get_contents($p), true) ?: []) : []; }
function write_json(string $p, array $v): void {
    $tmp = $p . '.' . bin2hex(random_bytes(8)) . '.tmp';
    if (file_put_contents($tmp, json_encode($v, JSON_THROW_ON_ERROR), LOCK_EX) === false || !rename($tmp, $p)) throw new RuntimeException('Could not save changes.');
    chmod($p, 0600);
}
function respond(array $v, int $code = 200): never { http_response_code($code); header('Content-Type: application/json'); echo json_encode($v); exit; }
function esc(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function valid_id(string $s): bool { return (bool)preg_match('/^[a-f0-9]{32}$/D', $s); }
function fail(string $s, int $code=400): never { respond(['error'=>$s], $code); }
$action = (string)($_GET['action'] ?? '');
$videoId = (string)($_GET['v'] ?? $_GET['id'] ?? '');
$defaultSpeed = 1.0;
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Cache-Control: no-store, private');
header('X-Frame-Options: SAMEORIGIN');
if ($action === 'captions') {
    if (!valid_id($videoId)) { http_response_code(404); exit; }
    $meta = read_json("$store/videos/$videoId.json");
    if (empty($meta['cues'])) { http_response_code(404); exit; }
    header('Content-Type: text/vtt; charset=utf-8');
    echo "WEBVTT\n\n";
    foreach ($meta['cues'] as [$a,$b,$line]) {
        foreach ([$a,$b] as $t) {
            printf('%02d:%02d:%02d.%03d', intdiv($t,3600000), intdiv($t,60000)%60, intdiv($t,1000)%60, $t%1000);
            echo $t === $a ? ' --> ' : "\n";
        }
        echo htmlspecialchars($line, ENT_NOQUOTES|ENT_SUBSTITUTE, 'UTF-8'), "\n\n";
    }
    exit;
}
function posted_cues(): array {
    $raw = (string)($_POST['cues'] ?? '[]');
    if (strlen($raw)>1048576) fail('Caption data exceeds 1 MB.');
    $list=json_decode($raw,true,5);
    if (!is_array($list) || !array_is_list($list) || count($list)>10000) fail('Invalid captions.');
    $last=-1;
    foreach ($list as $cue) {
        if (!is_array($cue) || !array_is_list($cue) || count($cue)!==3) fail('Invalid subtitle.');
        [$a,$b,$line]=$cue;
        if (!is_int($a) || !is_int($b) || $a<0 || $a<$last || $b<=$a || $b>359999999 ||
            !is_string($line) || !trim($line) || strlen($line)>4000 || preg_match('/[\x00-\x1f]/',$line)) fail('Check subtitle text and timings.');
        $last=$a;
    }
    return $list;
}
if ($action === 'media') {
    if (!valid_id($videoId)) { http_response_code(404); exit; }
    $meta=read_json("$store/videos/$videoId.json");
    $file="$store/videos/$videoId.bin";
    if (!$meta || !is_file($file)) { http_response_code(404); exit; }
    $size=filesize($file); $start=0; $end=$size-1;
    header('Content-Type: '.($meta['mime'] === 'video/webm' ? 'video/webm' : 'video/mp4'));
    header('Accept-Ranges: bytes');
    if (isset($_SERVER['HTTP_RANGE'])) {
        if (!preg_match('/^bytes=(\d*)-(\d*)$/D', trim($_SERVER['HTTP_RANGE']), $m) || ($m[1]==='' && $m[2]==='')) { header("Content-Range: bytes */$size"); http_response_code(416); exit; }
        if ($m[1]==='') { $start=max(0,$size-(int)$m[2]); }
        else { $start=(int)$m[1]; if ($m[2]!=='') $end=min($end,(int)$m[2]); }
        if ($start>$end || $start>=$size) { header("Content-Range: bytes */$size"); http_response_code(416); exit; }
        http_response_code(206); header("Content-Range: bytes $start-$end/$size");
    }
    header('Content-Length: '.($end-$start+1));
    if ($_SERVER['REQUEST_METHOD']==='HEAD') exit;
    set_time_limit(0); while(ob_get_level()) ob_end_clean();
    $in=fopen($file,'rb'); fseek($in,$start); $left=$end-$start+1;
    while($left>0 && !connection_aborted()) { $buf=fread($in,min(262144,$left)); if($buf===false || $buf==='') break; echo $buf; $left-=strlen($buf); flush(); }
    fclose($in); exit;
}
session_name('siavash_video_owner');
session_set_cookie_params(['lifetime'=>0,'path'=>$base,'secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
ini_set('session.use_strict_mode','1'); session_start();
if (!isset($_SESSION['csrf'])) $_SESSION['csrf']=bin2hex(random_bytes(32));
$csrf=$_SESSION['csrf'];
$config=read_json($configPath);
$owner=isset($_SESSION['owner_until']) && $_SESSION['owner_until']>time() && isset($config['password']);
$setupKey=(string)($_GET['setup']??'');
$bootstrapFile=__DIR__.'/bootstrap.php';
$bootstrapHash=is_file($bootstrapFile) ? (require $bootstrapFile) : '';
$canSetup=!$config && is_string($bootstrapHash) && strlen($bootstrapHash)===64 && hash_equals($bootstrapHash, hash('sha256',$setupKey));
$error='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!hash_equals($csrf,(string)($_SERVER['HTTP_X_CSRF_TOKEN']??$_POST['csrf']??''))) fail('Your session expired. Reload the page and try again.',403);
    if ($action==='login' || $action==='setup') {
        $ipHash=hash('sha256',$_SERVER['REMOTE_ADDR']??'unknown'); $limitPath="$store/limits/$ipHash.json"; $limit=read_json($limitPath);
        if (($limit['until']??0)>time() && ($limit['count']??0)>=10) { http_response_code(429); $error='Too many attempts. Please try again in 15 minutes.'; }
        else {
            $password=(string)($_POST['password']??'');
            if ($action==='setup' && $canSetup && strlen($password)>=12 && strlen($password)<=200) {
                $lock=fopen("$store/setup.lock",'c'); flock($lock,LOCK_EX);
                if (is_file($configPath)) { flock($lock,LOCK_UN); fail('The owner account is already set up.',409); }
                write_json($configPath,['password'=>password_hash($password,PASSWORD_DEFAULT),'created'=>time()]);
                flock($lock,LOCK_UN); fclose($lock);
                session_regenerate_id(true); $_SESSION['owner_until']=time()+28800;
                header('Location: '.$base); exit;
            }
            elseif ($action==='login' && isset($config['password']) && password_verify($password,$config['password'])) {
                session_regenerate_id(true); $_SESSION['owner_until']=time()+28800; write_json($limitPath,['count'=>0,'until'=>0]); header('Location: '.$base); exit;
            }
            else { write_json($limitPath,['count'=>($limit['until']??0)>time()?($limit['count']??0)+1:1,'until'=>time()+900]); $error=$action==='setup'?'Use a password of at least 12 characters.':'That password did not match.'; }
        }
    }
    elseif ($action==='logout') { $_SESSION=[]; session_destroy(); header('Location: '.$base); exit; }
    else {
        if (!$owner) fail('Sign in to upload a video.',401);
        try {
            if ($action==='init') {
                $title=trim((string)($_POST['title']??'')); $name=(string)($_POST['name']??''); $size=(int)($_POST['size']??0);
                if (!$title || strlen($title)>240) fail('Enter a title of up to 240 characters.');
                if ($size<1 || $size>MAX_VIDEO || !preg_match('/\.(mp4|webm)$/iD',$name)) fail('Choose an MP4 or WebM video up to 2 GB.');
                $used=0; foreach(glob("$store/videos/*.bin")?:[] as $p) $used+=filesize($p);
                if ($used+$size>21474836480 || disk_free_space($store)<$size+52428800) fail('Video storage is full.',507);
                $id=bin2hex(random_bytes(16));
                write_json("$store/uploads/$id.json",['title'=>$title,'size'=>$size,'next'=>0,'bytes'=>0,'created'=>time(),'ext'=>strtolower(pathinfo($name,PATHINFO_EXTENSION))]);
                respond(['id'=>$id,'chunkSize'=>CHUNK]);
            }
            if (!valid_id($videoId)) fail('Upload not found.',404);
            if ($action==='subtitles') {
                $path="$store/videos/$videoId.json";
                $m=read_json($path);
                if (!$m) fail('Video not found.',404);
                $m['cues']=posted_cues();
                write_json($path,$m);
                respond(['ok'=>true]);
            }
            $manifest="$store/uploads/$videoId.json"; $part="$store/uploads/$videoId.part";
            $lock=fopen("$store/uploads/$videoId.lock",'c'); if(!$lock) throw new RuntimeException('Upload is unavailable.'); flock($lock,LOCK_EX);
            $upload=read_json($manifest); if(!$upload) fail('Upload not found. Please select the file again.',404);
            if ($action==='chunk') {
                $index=(int)($_GET['index']??-1);
                if($index<$upload['next']) respond(['next'=>$upload['next']]);
                if($index!==$upload['next']) fail('Upload order changed. Retry this video.',409);
                $chunk=file_get_contents('php://input',false,null,0,CHUNK+1); $length=strlen($chunk?:'');
                if(!$length || $length>CHUNK || $upload['bytes']+$length>$upload['size']) fail('Invalid video chunk.');
                $out=fopen($part,'c+b'); fseek($out,$upload['bytes']); if(fwrite($out,$chunk)!==$length) throw new RuntimeException('Could not save the video.'); fclose($out);
                $upload['bytes']+=$length; $upload['next']++; write_json($manifest,$upload); respond(['next'=>$upload['next']]);
            }
            if($action==='finish') {
                if($upload['bytes']!==$upload['size'] || !is_file($part) || filesize($part)!==$upload['size']) fail('The upload is incomplete.',409);
                $mime=(new finfo(FILEINFO_MIME_TYPE))->file($part);
                if(!in_array($mime,['video/mp4','application/mp4','video/webm','video/quicktime'],true)) fail('This file is not a supported video.');
                $mime=$upload['ext']==='webm'?'video/webm':'video/mp4';
                $meta=['burned'=>($_POST['burned']??'')==='1','cues'=>posted_cues(),'id'=>$videoId,'title'=>$upload['title'],'size'=>$upload['size'],'mime'=>$mime,'created'=>time()];
                if(!rename($part,"$store/videos/$videoId.bin")) throw new RuntimeException('Could not finish the upload.');
                chmod("$store/videos/$videoId.bin",0600); write_json("$store/videos/$videoId.json",$meta);
                unlink($manifest); respond(['url'=>$base.'?v='.$videoId]);
            }
            fail('Unknown action.',404);
        } catch(Throwable $e) { fail('Could not save the video. Please try again.',500); }
    }
}
$video=[];
if($videoId!=='' && $action==='') { if(valid_id($videoId)) $video=read_json("$store/videos/$videoId.json"); if(!$video) http_response_code(404); }
$videos=[]; if($owner && !$videoId) { foreach(glob("$store/videos/*.json")?:[] as $p) { $v=read_json($p); if($v) $videos[]=$v; } usort($videos,fn($a,$b)=>$b['created']<=>$a['created']); }
$nonce=base64_encode(random_bytes(18));
header("Content-Security-Policy: default-src 'none'; script-src 'nonce-$nonce'; style-src 'nonce-$nonce'; img-src 'self' data:; media-src 'self' blob:; connect-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'self'");
session_write_close();
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title><?=esc($video['title']??'Videos')?> | Siavash Zahir</title>
<style nonce="<?=$nonce?>">
:root{color-scheme:light;--ink:#172b28;--muted:#68746e;--green:#174e40;--line:#dce3df;--paper:#f5f7f5}*{box-sizing:border-box}body{margin:0;background:var(--paper);color:var(--ink);font:16px/1.5 system-ui,sans-serif}a{color:var(--green)}header{max-width:1180px;margin:auto;padding:27px 28px;display:flex;justify-content:space-between;align-items:center}header a{text-decoration:none;font-size:15px;font-weight:700;letter-spacing:.03em}header span{font-size:13px;color:var(--muted)}main{max-width:1124px;margin:25px auto 60px;padding:0 24px}.eyebrow{text-transform:uppercase;letter-spacing:.15em;font-size:11px;font-weight:700;color:var(--muted);margin:0 0 12px}h1{font-size:clamp(25px,4vw,36px);line-height:1.2;letter-spacing:-.035em;margin:0 0 12px}p{color:var(--muted);margin:0 0 24px}.panel{background:white;border:1px solid var(--line);border-radius:16px;padding:30px}.narrow{max-width:460px;margin:70px auto}.player{background:#101519;border-radius:14px;overflow:hidden;box-shadow:0 12px 40px #162b2810}video{display:block;width:100%;max-height:72vh;min-height:180px;background:#101519}.bar{padding:17px 0;display:flex;gap:14px;align-items:center;justify-content:space-between;flex-wrap:wrap}.tools{display:flex;gap:10px;align-items:center}button,.button{font:inherit;font-size:14px;font-weight:600;border-radius:8px;padding:11px 17px;border:1px solid var(--line);background:white;color:var(--ink);cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;gap:7px}button:hover,.button:hover{border-color:#789c8f}button:disabled{opacity:.5;cursor:wait}.primary{background:var(--green);border-color:var(--green);color:white}input,select{font:inherit;border:1px solid #cbd5cf;border-radius:8px;background:white;color:var(--ink);padding:11px 12px}input:not([type=file]){width:100%}label{display:block;font-size:13px;font-weight:600;margin:18px 0 7px}select{padding:9px;font-size:14px}input[type=file]{width:100%;padding:22px;border-style:dashed;background:#f8faf8}input[type=file]::file-selector-button{background:#e8eeea;border:0;border-radius:6px;padding:8px 12px;margin-right:12px;cursor:pointer}form>button{margin-top:22px}.status{font-size:14px;min-height:24px;margin-top:15px;color:var(--green)}.error{color:#a02d27}.list{display:grid;gap:12px;margin-top:26px}.row{padding:20px 24px;background:white;border:1px solid var(--line);border-radius:12px;display:flex;gap:16px;align-items:center;justify-content:space-between}.row h2{font-size:16px;margin:0 0 3px;overflow-wrap:anywhere}.row small{color:var(--muted)}.row .tools{flex-shrink:0}progress{display:block;width:100%;height:7px;margin-top:20px;accent-color:var(--green)}.topline{display:flex;align-items:flex-start;justify-content:space-between;gap:18px;margin-bottom:25px}.topline form button{margin-top:0}footer{font-size:12px;color:var(--muted);padding-top:22px}#notice{font-size:13px;color:var(--green)}:focus-visible{outline:3px solid #77bda5;outline-offset:3px}@media(max-width:600px){header{padding:20px}main{padding:0 16px;margin-top:14px}.panel{padding:22px}.row{align-items:flex-start;flex-direction:column}.bar{gap:12px}.tools{flex-wrap:wrap}.row .tools{width:100%}.narrow{margin:35px auto}.topline{align-items:center}video{max-height:65vh}}
/* Keep controls outside the picture so recorded captions remain readable. */
body{background:#f3f5f3}header{max-width:1370px;padding:23px 30px;border-bottom:1px solid #e1e7e1}header a{letter-spacing:.075em;font-size:13px}main{max-width:1310px;margin:31px auto 45px}main:has(#video)>p.eyebrow{color:#738279;font-size:10px;margin-bottom:10px}main:has(#video)>h1{font-size:clamp(24px,3.2vw,34px);max-width:1000px}main:has(#video)>h1+p{display:none}.watch-meta{display:flex;align-items:center;justify-content:space-between;gap:20px;margin:21px 0 24px}.author{display:flex;gap:11px;align-items:center}.avatar{height:39px;width:39px;border-radius:50%;background:#dfeae3;color:#24543e;display:grid;place-items:center;font-size:12px;font-weight:700}.author strong{display:block;font-size:13px}.author small{display:block;font-size:11px;color:#7d8981}.share-button{padding:10px 17px;box-shadow:0 3px 8px #174e4012}.player{border:1px solid #1f2d27;background:#101519;border-radius:15px;box-shadow:0 14px 40px #10251b12}.stage{position:relative;background:#101519;display:flex;justify-content:center}video{max-height:none;height:auto;width:100%;max-width:1120px;min-height:0;margin:auto}.center-play{position:absolute;top:46%;left:50%;transform:translate(-50%,-50%);border-radius:50px;padding:19px 29px;background:#f9fff9ee;color:#193e2d;border:1px solid #fff;box-shadow:0 8px 35px #0004;font-size:15px}.center-play:hover{background:#fff}.player-controls{background:#161f1b;padding:13px 20px 15px;color:#e6efe9;border-top:1px solid #29382e}.control-row{display:flex;justify-content:space-between;align-items:center;gap:16px;margin-top:12px}.player-controls button,.player-controls select{border:1px solid #35483c;background:#202e25;color:#e6efe9;font-size:12px;padding:8px 10px;border-radius:7px}.player-controls button:hover{background:#304539}.player-controls select{padding:7px}.player-controls .tools{gap:8px}.time{font-size:12px;font-variant-numeric:tabular-nums;color:#afc0b4;margin-left:5px}.player-controls input[type=range]{border:0;border-radius:8px;padding:0;cursor:pointer;accent-color:#a2d9b5;width:100%;height:5px;background:#37483b}#seek{display:block;margin:3px 0 6px;width:100%;height:5px}#volume{width:65px}.viewer-foot{display:flex;justify-content:space-between;font-size:11px;color:#879188;padding:16px 3px}.sr-only{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}[hidden]{display:none!important}.panel{box-shadow:0 8px 30px #173b2310}.topline{margin-bottom:27px}.topline h1{font-size:36px}.panel:has(#upload){padding:30px 34px}input[type=file]{padding:32px;background:#f4f8f4;border:1px dashed #aac0af}.row{box-shadow:0 2px 9px #15321c04}.player:fullscreen{display:flex;flex-direction:column;justify-content:center;border:0;border-radius:0;background:#101519}.player:fullscreen .stage{flex:1;min-height:0;align-items:center}.player:fullscreen video{max-width:100%;max-height:calc(100vh - 100px);height:100%;object-fit:contain}.player:fullscreen .player-controls{flex-shrink:0;width:100%}main:has(#video) footer{display:none}@media(min-width:1000px){video{max-height:none;width:100%;max-width:100%}.stage{min-height:340px}}@media(max-width:700px){header{padding:18px 20px}.watch-meta{margin:18px 0}.author small{display:none}.share-button{font-size:12px;padding:10px 12px}.player-controls{padding:12px}.control-row{gap:10px;flex-wrap:wrap}.player-controls .tools{gap:6px}.time{font-size:11px}#volume{display:none}.viewer-foot span:first-child{display:none}.panel:has(#upload){padding:22px}.topline h1{font-size:29px}.center-play{font-size:13px;padding:14px 21px}main:has(#video){margin-top:22px}}
[hidden]{display:none!important}
:root{--green:#145640;--ink:#142d25;--paper:#f6f8f6}
body{background:var(--paper)}
button,select,.button{touch-action:manipulation;min-height:44px}
button:focus-visible,select:focus-visible,summary:focus-visible,.attach:focus-within{outline:3px solid #56b296;outline-offset:2px}
h1,.row h2{overflow-wrap:anywhere}
header{max-width:1420px;padding:18px 4%;font-size:13px}
main{width:92%;max-width:1350px;padding:0;margin:25px auto}
main:has(#upload){max-width:900px}
main:has(#video)>p.eyebrow,main:has(#video) .author small{display:none}
main:has(#video)>h1{font-size:clamp(22px,2.4vw,34px);line-height:1.15;letter-spacing:-.035em;margin:0}
.watch-meta{margin:14px 0 20px;align-items:center}
.layout{display:grid;grid-template-columns:minmax(0,1fr);gap:18px;align-items:start}
@media(min-width:1000px){.layout:has(details){grid-template-columns:minmax(0,1fr) minmax(285px,25%)}}
.player{min-width:0;border:none;background:#101b1a;box-shadow:0 10px 30px #122b2110}
.stage{min-height:0;background:#0f1918;align-items:center}
#video{max-width:100%;width:100%;max-height:70dvh;object-fit:contain;background:transparent}
#video::cue{font:500 1em sans-serif;background:#081614e8;color:white}
#centerPlay{top:50%;height:70px;width:70px;border-radius:50%;padding:0;display:grid;place-items:center;background:#fff;color:#135340;border:3px solid #ffffff88}
#centerPlay svg{width:32px;height:32px}
#playerControls{padding:0 14px 9px;background:#11221f}
#seek{display:block;height:29px;margin:0;accent-color:#84ebbe;background:transparent}
.control-row,.player-controls .tools{display:flex;align-items:center;flex-wrap:nowrap;gap:5px;margin:0}
.control-row{justify-content:space-between}
.player-controls button,.player-controls select{display:grid;place-items:center;padding:0 8px;min-width:44px;background:transparent;color:white;border:0;font-size:14px;font-weight:600}
.player-controls select{background:#243b34;cursor:pointer}
#volume{width:72px;height:25px;margin:0;background:transparent}
#cc[aria-pressed=true]{color:#98f6cc;box-shadow:inset 0 -3px #98f6cc}
#time{white-space:nowrap;color:#e0ece7;font-size:13px}
.player:fullscreen #video{max-height:calc(100dvh - 85px);height:100%}
#transcript{background:white;box-shadow:0 0 0 1px #d9e4dd;border-radius:16px;min-width:0;overflow:hidden}
summary{padding:16px 19px;cursor:pointer;font-size:16px;font-weight:650;letter-spacing:-.02em}
summary::marker{color:#31765d}
.lines{height:min(39vw,64dvh);position:relative;overflow-y:auto;border-top:1px solid #e1eae4;padding:6px;scrollbar-width:thin}
.cue{display:flex;width:100%;gap:11px;align-items:baseline;text-align:left;background:white;color:#384d47;border:none;line-height:1.5;font-size:14px;font-weight:400;padding:12px 10px;white-space:normal;overflow-wrap:anywhere}
.cue time{color:#14634a;font-weight:650;font-size:12px;font-variant-numeric:tabular-nums}
.cue:hover{background:#f1f6f4}
.cue[aria-current]{background:#dbf5e9;color:#0e4a36}
.cue:focus-visible{outline-offset:-3px}
.attach{position:relative;display:inline-flex;margin:0;cursor:pointer;align-items:center}
.attach input{position:absolute;inset:0;opacity:0;width:100%;cursor:pointer}
.row,.row .tools{flex-wrap:wrap}
.hint{font-size:14px;color:#54655e}
#upload input{max-width:100%;font-size:16px}
#uploadStatus button{margin-left:10px}
@media(max-width:999px){
.layout{gap:14px}.lines{height:35dvh}.cue{font-size:15px}.viewer-foot{display:none}
}
@media(max-width:720px){
header{padding:14px 4%;font-size:11px}header a{font-size:11px}
main:has(#video){margin:18px auto;width:100%}
main:has(#video)>h1,.watch-meta,#transcript{margin-inline:4%}
.watch-meta,.watch-meta .tools,.author{display:flex;flex-direction:row;flex-wrap:wrap;align-items:center;gap:8px;width:auto}
.watch-meta{justify-content:space-between;margin-block:12px 16px}
.watch-meta .author strong{font-size:13px}.watch-meta .avatar{width:30px;height:30px}
.watch-meta .share-button{font-size:13px;padding:8px 13px;width:auto}
#notice{position:fixed;bottom:10px;left:10px;z-index:2;background:white}
.player{border-radius:0}#centerPlay{height:54px;width:54px}
#volume{display:none}#playerControls{padding:0 6px 4px}
#seek{height:30px;width:96%;margin:auto}
.control-row,.player-controls .tools{gap:0}
.player-controls button,.player-controls select{padding:0 3px;min-width:44px;font-size:13px}
#time{font-size:11px;margin-left:2px}
.panel{padding:18px}.row .tools{gap:6px}
}
@media(max-width:389px){#backTen{display:none}.watch-meta .avatar{display:none}.player-controls select{width:58px}}
@media(max-width:339px){#time{font-size:10px}.control-row{flex-wrap:wrap}}
@media(orientation:landscape) and (max-height:530px){#video{max-height:calc(100dvh - 83px)}}
.cue time{white-space:nowrap;flex:none;min-width:35px}
.cue span{min-width:0}
#notice:empty{display:none}
@media(max-width:720px){.watch-meta #notice{position:absolute;clip-path:inset(50%);width:1px;height:1px;overflow:hidden}.lines{height:min(48dvh,420px)}}
#subline{display:grid;place-items:center;text-align:center;padding:8px 15px;background:#11221f;color:#fff;font-size:clamp(16px,1.3vw,21px);line-height:1.35;min-height:3.7em;overflow-wrap:anywhere;max-height:25dvh;overflow:auto}
#player:fullscreen #subline{flex-shrink:0;min-height:0;padding:4px 10px;font-size:clamp(15px,2.5vh,25px)}
#player:fullscreen:has(#subline:not([hidden])) #video{max-height:calc(100dvh - 152px)}
@media(max-height:520px) and (orientation:landscape){#player:has(#subline:not([hidden])) #video{max-height:calc(100dvh - 145px)}}
#upload label:first-child{margin-top:0}
#upload .baked{display:flex;align-items:center;gap:10px;cursor:pointer}
#burned{height:20px;width:20px;flex-shrink:0;margin:0;accent-color:var(--green)}
</style></head><body><header><a href="https://siavash.tech">SIAVASH ZAHIR</a><span>Video walkthroughs</span></header><main>
<?php if($video): ?>
<p class="eyebrow">Shared walkthrough</p><h1><?=esc($video['title'])?></h1><p>Prepared by Siavash Zahir</p>
<div class="watch-meta"><div class="author"><span class="avatar">SZ</span><div><strong>Siavash Zahir</strong><small>HubSpot &amp; CRM walkthrough</small></div></div><div class="tools"><span id="notice" role="status"></span><button class="primary share-button" data-copy="<?=esc($base)?>?v=<?=esc($videoId)?>">Copy video link</button></div></div>
<div class="layout"><div class="player" id="player"><div class="stage"><video id="video" controls playsinline preload="metadata" tabindex="0" aria-label="<?=esc($video['title'])?>"><source src="<?=esc($base)?>?action=media&amp;id=<?=esc($videoId)?>#t=0.1" type="<?=esc($video['mime'])?>"><?php if(!empty($video['cues']) && empty($video['burned'])): ?><track default kind="captions" label="English" srclang="en" src="?action=captions&amp;id=<?=esc($videoId)?>"><?php endif; ?>Your browser cannot play this video.</video><button id="centerPlay" class="center-play" aria-label="Play video" hidden>Play video</button></div>
<div class="player-controls" id="playerControls" hidden><input id="seek" type="range" min="0" max="100" step="0.05" value="0" aria-label="Seek video"><div class="control-row"><div class="tools"><button id="playPause" aria-label="Play">Play</button><button id="backTen" aria-label="Rewind 10 seconds">-10s</button><span class="time" id="time">0:00 / 0:00</span></div><div class="tools"><button id="mute" aria-label="Mute">Sound on</button><input id="volume" type="range" min="0" max="1" step="0.05" value="1" aria-label="Volume"><label for="speed" class="sr-only">Playback speed</label><select id="speed" aria-label="Playback speed"><option value="0.5" <?=$defaultSpeed===0.5?'selected':''?>>0.5x</option><option value="0.75" <?=$defaultSpeed===0.75?'selected':''?>>0.75x</option><option value="1" <?=$defaultSpeed===1.0?'selected':''?>>1x</option><option value="1.25" <?=$defaultSpeed===1.25?'selected':''?>>1.25x</option><option value="1.5" <?=$defaultSpeed===1.5?'selected':''?>>1.5x</option><option value="1.75" <?=$defaultSpeed===1.75?'selected':''?>>1.75x</option><option value="2" <?=$defaultSpeed===2.0?'selected':''?>>2x</option></select><button id="cc" aria-label="Captions" aria-pressed="true" hidden>CC</button><button id="fullscreen" aria-label="Fullscreen">Fullscreen</button></div></div></div></div>
<?php if(!empty($video['cues'])): ?>
<details id="transcript" open><summary>Transcript</summary>
<div class="lines"><?php foreach($video['cues'] as [$a,$b,$line]): ?>
<button type="button" class="cue" data-start="<?=$a?>" data-end="<?=$b?>"><time><?=intdiv($a,60000)?>:<?=sprintf('%02d',intdiv($a,1000)%60)?></time><span><?=esc($line)?></span></button>
<?php endforeach; ?></div></details>
<?php endif; ?></div>
<div class="viewer-foot"><span>Use Space to pause. Arrow keys skip 5 seconds.</span><span>Shared by Siavash</span></div>
<p id="playerror" class="status error" role="alert"></p>
<?php elseif($videoId): ?><div class="panel narrow"><h1>Video unavailable</h1><p>Check the link with the person who shared this video.</p></div>
<?php elseif($owner): ?>
<div class="topline"><div><p class="eyebrow">Your video space</p><h1>Video library</h1></div><form method="post" action="?action=logout"><input type="hidden" name="csrf" value="<?=$csrf?>"><button>Sign out</button></form></div>
<section class="panel"><form id="upload"><label for="title">Video title</label><input id="title" name="title" maxlength="240" placeholder="For example: HubSpot handover" required><label for="file">Video file</label><input id="file" type="file" accept="video/mp4,video/webm,.mp4,.webm" required><small>MP4 or WebM · Up to 2 GB</small>
<label for="subs">Subtitles <small>Optional</small></label>
<input type="file" id="subs" accept=".srt,.vtt">
<small>Attach an SRT or VTT file for a clickable transcript and switchable captions.</small>
<label class="baked"><input type="checkbox" id="burned"> Captions are already visible in the video</label>
<small>When checked, the subtitle file adds a transcript only.</small>
<p class="hint">Anyone with the link can watch. Share it only with your intended viewers.</p><button class="primary" id="uploadButton">Upload video</button><progress id="progress" value="0" max="100" hidden></progress><div class="status" id="uploadStatus" role="status" aria-live="polite"></div></form></section>
<div class="list" id="list"><?php foreach($videos as $v): ?><article class="row"><div><h2><?=esc($v['title'])?></h2><small><?=gmdate('j M Y',$v['created'])?> - <?=number_format($v['size']/1048576,1)?> MB</small></div><div class="tools"><a class="button" href="?v=<?=esc($v['id'])?>" target="_blank" rel="noopener">View video</a><label class="button attach"><?=empty($v['cues'])?'Add subtitles':'Replace subtitles'?><input type="file" class="subtitle-edit" data-id="<?=esc($v['id'])?>" accept=".srt,.vtt"></label><button data-copy="<?=esc($base)?>?v=<?=esc($v['id'])?>">Copy link</button></div></article><?php endforeach; ?></div><p id="notice" role="status"></p>
<?php elseif($canSetup || $config): ?>
<section class="panel narrow"><p class="eyebrow">Owner access</p><h1><?=$canSetup?'Set your upload password':'Sign in to upload'?></h1><p><?=$canSetup?'Choose a password for your upload area. Clients can open their share links without signing in.':'Your videos and upload controls are available here.'?></p>
<?php if($error):?><p class="error" role="alert"><?=esc($error)?></p><?php endif;?>
<form method="post" action="?action=<?=$canSetup?'setup&amp;setup='.esc($setupKey):'login'?>"><input type="hidden" name="csrf" value="<?=$csrf?>"><label for="password">Password</label><input id="password" name="password" type="password" autocomplete="<?=$canSetup?'new-password':'current-password'?>" <?=$canSetup?'minlength="12"':''?> maxlength="200" required><button class="primary"><?=$canSetup?'Create upload access':'Sign in'?></button></form></section>
<?php else: ?><section class="panel narrow"><h1>Video walkthroughs</h1><p>Open the video link shared with you to watch a walkthrough.</p></section><?php endif;?>
<footer>Siavash Zahir - HubSpot, CRM &amp; automation</footer></main>
<script nonce="<?=$nonce?>">
const csrf=<?=json_encode($csrf)?>;
const notice=document.querySelector('#notice');
async function copyLink(value,button){const shared=new URL(value,location.origin);shared.searchParams.delete('speed');const url=shared.href;try{await navigator.clipboard.writeText(url);if(notice){notice.textContent='Link copied';setTimeout(()=>notice.textContent='',2000);}const old=button.textContent;button.textContent='Copied';setTimeout(()=>button.textContent=old,1800);}catch{prompt('Copy this video link:',url);}}
document.addEventListener('click',e=>{const button=e.target.closest('[data-copy]');if(button)copyLink(button.dataset.copy,button);});
const video=document.querySelector('#video');
if(video){
const player=document.querySelector('#player'),play=document.querySelector('#playPause'),center=document.querySelector('#centerPlay'),seek=document.querySelector('#seek'),time=document.querySelector('#time'),mute=document.querySelector('#mute'),volume=document.querySelector('#volume');
video.defaultPlaybackRate=Number(document.querySelector('#speed').value);video.playbackRate=video.defaultPlaybackRate;video.controls=false;document.querySelector('#playerControls').hidden=false;center.hidden=false;
const clock=t=>Number.isFinite(t)?Math.floor(t/60)+':'+String(Math.floor(t%60)).padStart(2,'0'):'0:00';
function update(){const duration=video.duration||0;time.textContent=clock(video.currentTime)+' / '+clock(duration);seek.value=duration?video.currentTime/duration*100:0;seek.setAttribute('aria-valuetext',clock(video.currentTime)+' of '+clock(duration));seek.style.setProperty('--played',seek.value+'%');}
async function toggle(){try{if(video.paused)await video.play();else video.pause();}catch{document.querySelector('#playerror').textContent='Playback could not start. Please try again.';}}
play.addEventListener('click',toggle);center.addEventListener('click',toggle);video.addEventListener('click',toggle);
video.addEventListener('play',()=>{play.textContent='Pause';play.setAttribute('aria-label','Pause');center.hidden=true;});video.addEventListener('pause',()=>{play.textContent='Play';play.setAttribute('aria-label','Play');center.hidden=false;});
video.addEventListener('timeupdate',update);video.addEventListener('loadedmetadata',update);video.addEventListener('durationchange',update);
seek.addEventListener('input',()=>{if(Number.isFinite(video.duration))video.currentTime=Number(seek.value)/100*video.duration;update();});
document.querySelector('#backTen').addEventListener('click',()=>{video.currentTime=Math.max(0,video.currentTime-10);update();});
mute.addEventListener('click',()=>video.muted=!video.muted);volume.addEventListener('input',()=>{video.volume=Number(volume.value);video.muted=video.volume===0;});video.addEventListener('volumechange',()=>{mute.textContent=video.muted?'Muted':'Sound on';mute.setAttribute('aria-label',video.muted?'Unmute':'Mute');volume.value=video.muted?0:video.volume;});
document.querySelector('#speed').addEventListener('change',e=>video.playbackRate=Number(e.target.value));document.querySelector('#fullscreen').addEventListener('click',async()=>{try{if(document.fullscreenElement)await document.exitFullscreen();else if(player.requestFullscreen)await player.requestFullscreen();else if(video.webkitEnterFullscreen)video.webkitEnterFullscreen();}catch{if(video.webkitEnterFullscreen)video.webkitEnterFullscreen();else document.querySelector('#playerror').textContent='Fullscreen is unavailable in this browser.';}});
player.addEventListener('keydown',e=>{if(e.target.matches('input,select,button'))return;if(e.code==='Space'){e.preventDefault();toggle();}else if(e.code==='ArrowRight'){e.preventDefault();video.currentTime=Math.min(video.duration,video.currentTime+5);}else if(e.code==='ArrowLeft'){e.preventDefault();video.currentTime=Math.max(0,video.currentTime-5);}});
video.addEventListener('error',()=>document.querySelector('#playerror').textContent='This video could not be played. Try another browser or ask for an MP4 version.');update();}
const form=document.querySelector('#upload');let uploading=false;
if(form){const fileInput=document.querySelector('#file'),titleInput=document.querySelector('#title');fileInput.addEventListener('change',()=>{if(!titleInput.value&&fileInput.files[0])titleInput.value=fileInput.files[0].name.replace(/\.[^.]+$/,'');});
form.addEventListener('submit',async e=>{e.preventDefault();if(uploading)return;const file=fileInput.files[0];const status=document.querySelector('#uploadStatus'),button=document.querySelector('#uploadButton'),progress=document.querySelector('#progress');if(!file)return;if(!/\.(mp4|webm)$/i.test(file.name)||file.size>2147483648){status.textContent='Choose an MP4 or WebM video up to 2 GB.';return;}uploading=true;button.disabled=true;progress.hidden=false;progress.value=0;status.classList.remove('error');
try{async function api(action,body,extra=''){const response=await fetch('?action='+action+extra,{method:'POST',headers:{'X-CSRF-Token':csrf},body});const result=await response.json();if(!response.ok)throw Error(result.error||'Upload failed.');return result;}
const data=new FormData();data.set('title',titleInput.value);data.set('name',file.name);data.set('size',file.size);status.textContent='Starting upload...';const burned=document.getElementById("burned").checked;const cues=await parseCaptions(document.querySelector('#subs').files[0]);
const upload=await api('init',data);let index=0;
for(let offset=0;offset<file.size;offset+=upload.chunkSize){const chunk=file.slice(offset,offset+upload.chunkSize);let result;for(let attempt=0;attempt<3;attempt++){try{result=await api('chunk',chunk,'&id='+upload.id+'&index='+index);break;}catch(error){if(attempt===2)throw error;await new Promise(r=>setTimeout(r,1000*(attempt+1)));}}index=result.next;const percent=Math.round(Math.min(file.size,offset+chunk.size)/file.size*100);progress.value=percent;status.textContent='Uploading... '+percent+'%';}
status.textContent='Finishing your video...';const finish=new FormData();finish.set('cues',cues);finish.set('burned',burned?'1':'0');const done=await api('finish',finish,'&id='+upload.id);status.replaceChildren();const text=document.createTextNode('Ready to share. ');const view=document.createElement('a');view.href=done.url;view.target='_blank';view.rel='noopener';view.textContent='View video';const copy=document.createElement('button');copy.type='button';copy.dataset.copy=done.url;copy.textContent='Copy link';status.append(text,view,copy);document.querySelector('#list').prepend(Object.assign(document.createElement('p'),{textContent:'Refresh to see the new video in your library.'}));progress.value=100;form.reset();
}catch(error){status.classList.add('error');status.textContent=error.message||'Upload failed. Please try again.';}finally{uploading=false;button.disabled=false;}});window.addEventListener('beforeunload',e=>{if(uploading){e.preventDefault();e.returnValue='';}});}

async function parseCaptions(file){
  if(!file)return '[]';
  if(!/\.(srt|vtt)$/i.test(file.name)||file.size>1048576)throw Error('Choose a UTF-8 SRT or VTT file up to 1 MB.');
  const blocks=(await file.text()).replace(/^\uFEFF/,'').replace(/\r\n?/g,'\n').trim().split(/\n[ \t]*\n+/);
  const ms=t=>{
    const m=t.match(/^(?:(\d{1,2}):)?([0-5]\d):([0-5]\d)[,.](\d{3})$/);
    if(!m)throw Error('Invalid subtitle timestamp: '+t.slice(0,24));
    return ((Number(m[1]||0)*60+Number(m[2]))*60+Number(m[3]))*1000+Number(m[4]);
  };
  const cues=[];
  for(const block of blocks){
    if(/^(WEBVTT|NOTE|STYLE|REGION)(\s|$)/.test(block))continue;
    const lines=block.split('\n');
    if(!lines[0].includes('-->'))lines.shift();
    const m=(lines.shift()||'').trim().match(/^(\S+)\s+-->\s+(\S+)/);
    const text=lines.join(' ').replace(/<[^>]+>/g,'').replace(/\s+/g,' ').trim();
    if(!m||!text||text.includes('\uFFFD')||new Blob([text]).size>4000)throw Error('Check subtitle '+(cues.length+1)+' and save as UTF-8.');
    const start=ms(m[1]),end=ms(m[2]);
    if(end<=start || start<(cues.at(-1)?.[0]??0))throw Error('Check timing at subtitle '+(cues.length+1));
    cues.push([start,end,text]);
  }
  const data=JSON.stringify(cues);
  if(!cues.length||cues.length>10000||new Blob([data]).size>1048576)throw Error('Choose a valid subtitle file with up to 10,000 cues and 1 MB of text.');
  return data;
}
document.querySelectorAll('.subtitle-edit').forEach(input=>input.onchange=async()=>{
  if(!input.files.length)return;
  const row=input.closest('article');
  try{
    const fd=new FormData();fd.set('cues',await parseCaptions(input.files[0]));
    if(!confirm('Save these subtitles for '+row.querySelector('h2').textContent+'? This updates the existing link.'))return;
    const res=await fetch('?action=subtitles&id='+input.dataset.id,{method:'POST',headers:{'X-CSRF-Token':csrf},body:fd});
    const payload=await res.json();if(!res.ok||!payload.ok)throw Error(payload.error||'Could not save subtitles.');
    input.parentNode.firstChild.textContent='Replace subtitles';
    alert('Subtitles saved. Reload the viewer to see them.');
  }catch(e){alert(e.message)}finally{input.value=''}
});
if(video){
  const $=id=>document.getElementById(id), cc=$('cc'), list=$('transcript'), box=$('player');
  const url=new URL(location.href);
  if(url.searchParams.has('speed')){url.searchParams.delete('speed');history.replaceState(null,'',url)}
  video.defaultPlaybackRate=video.playbackRate=1;$('speed').value='1';
  const glyphs={
    play:'M6 4L19 12L6 20Z',pause:'M8 5V19M16 5V19',
    sound:'M3 9H7L12 5V19L7 15H3Z M16 8Q20 12 16 16 M19 5Q26 12 19 19',
    quiet:'M3 9H7L12 5V19L7 15H3Z M16 9L22 15M22 9L16 15',
    full:'M3 9V3H9 M15 3H21V9 M21 15V21H15 M9 21H3V15'
  };
  function icon(el,key){
    el.innerHTML='<svg aria-hidden="true" viewBox="0 0 24 24" width="22" height="22" fill="'+(key==='play'?'currentColor':'none')+'" stroke="currentColor" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"><path d="'+glyphs[key]+'"/></svg>';
  }
  function paint(){
    icon($('playPause'),video.paused?'play':'pause');icon($('mute'),video.muted||video.volume===0?'quiet':'sound');
    $('centerPlay').hidden=!video.paused||video.currentTime>.15&&!video.ended;
  }
  icon($('fullscreen'),'full');icon($('centerPlay'),'play');paint();
  for(const ev of ['play','pause','volumechange','ended','seeked'])video.addEventListener(ev,paint);
  $('mute').addEventListener('click',()=>{if(!video.volume){video.volume=.8;video.muted=false}});
  if(list){
    const track=video.textTracks[0],lines=Array.from(list.querySelectorAll('.cue')),scroll=list.querySelector('.lines');
    let active,hold=0;
    if(track){
      const strip=document.createElement('div');
      strip.id='subline';
      box.insertBefore(strip,$('playerControls'));
      track.mode='hidden';
      const display=()=>{
        strip.textContent=Array.from(track.activeCues||[],c=>c.getCueAsHTML().textContent).join(' ');
      };
      track.addEventListener('cuechange',display);
      display();
      cc.hidden=false;
      cc.onclick=()=>{
        strip.hidden=!strip.hidden;
        cc.setAttribute('aria-pressed',String(!strip.hidden));
        display();
      };
      video.addEventListener('webkitbeginfullscreen',()=>track.mode=strip.hidden?'hidden':'showing');
      video.addEventListener('webkitendfullscreen',()=>{track.mode='hidden';display()});
      video.querySelector('track').onerror=()=>{strip.hidden=true;cc.hidden=true;$('playerror').textContent='Captions unavailable. Use the transcript below.'};
    }
    for(const ev of ['wheel','touchmove'])scroll.addEventListener(ev,()=>hold=Date.now()+4500,{passive:true});
    lines.forEach(el=>el.onclick=()=>{hold=0;video.currentTime=Number(el.dataset.start)/1000;video.play().catch(()=>{})});
    function sync(){
      let lo=0,hi=lines.length,t=video.currentTime*1000;
      while(lo<hi){let mid=(lo+hi)>>1;if(Number(lines[mid].dataset.start)<=t)lo=mid+1;else hi=mid}
      const next=lo&&t<Number(lines[lo-1].dataset.end)?lines[lo-1]:null;
      if(active===next)return;
      active?.removeAttribute('aria-current');active=next;
      if(active){
        active.setAttribute('aria-current','true');
        if(list.open&&Date.now()>hold)scroll.scrollTop=active.offsetTop-scroll.clientHeight*.35;
      }
    }
    video.addEventListener('timeupdate',sync);video.addEventListener('seeked',sync);
    list.ontoggle=()=>{active?.removeAttribute('aria-current');active=null;sync()};
  }

  if(!box.requestFullscreen&&!video.webkitEnterFullscreen)$('fullscreen').hidden=true;
}
</script></body></html>


