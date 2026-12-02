<?php
// innovAI · Hub comercial: solicitudes, llamadas y ventas de Álex y David.
// Datos fuera de public_html (hub-data/comercial). Pablo entra con su sesión del hub de innovAI.
declare(strict_types=1);
date_default_timezone_set('Europe/Madrid');
require dirname(__DIR__) . '/hub/lib/core.php';
session_boot();
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

const ESTADOS = [
    'nuevo' => ['Nuevo', '#2563EB'], 'contactado' => ['Llamada 1 hecha', '#7C3AED'], 'auditoria' => ['Auditoría enviada', '#0891B2'],
    'propuesta' => ['Propuesta enviada', '#D97706'], 'negociando' => ['Negociando', '#C2410C'], 'ganado' => ['Ganado', '#15803D'], 'perdido' => ['Perdido', '#6B7280'],
];
const TIPOS = ['Llamada', 'WhatsApp', 'Correo', 'Reunión (Meet)', 'Visita', 'Nota interna'];
const RESULTADOS = ['Contesta', 'No contesta', 'Interesado', 'Pide presupuesto', 'Lo pensará', 'No interesado', 'Venta cerrada'];

function cdir(): string { $d = hub_data_dir() . '/comercial'; if (!is_dir($d)) @mkdir($d, 0700, true); return $d; }
function cget(string $n, $def = []) { $f = cdir() . "/$n.json"; if (!is_file($f)) return $def; $j = json_decode((string)file_get_contents($f), true); return $j ?? $def; }
function cput(string $n, $v): void { $f = cdir() . "/$n.json"; $t = "$f.tmp"; file_put_contents($t, json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX); @chmod($t, 0600); rename($t, $f); }
function e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function now(): string { return date('Y-m-d H:i'); }
function fecha($s): string { if (!$s) return ''; $t = strtotime((string)$s); return $t ? date('d/m/Y H:i', $t) : (string)$s; }
function dia($s): string { if (!$s) return ''; $t = strtotime((string)$s); return $t ? date('d/m/Y', $t) : (string)$s; }
function stripe_post(string $path, array $data): array {
    $key = (string)cfg('stripe_links_key');
    if ($key === '') throw new RuntimeException('Falta la clave de Stripe para enlaces de pago (Pablo la pone en Ajustes del hub).');
    $ch = curl_init('https://api.stripe.com/v1/' . $path);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_USERPWD => $key . ':', CURLOPT_POSTFIELDS => http_build_query($data)]);
    $j = json_decode((string)curl_exec($ch), true); curl_close($ch);
    if (!is_array($j) || isset($j['error'])) throw new RuntimeException('Stripe: ' . ($j['error']['message'] ?? 'sin respuesta'));
    return $j;
}
function com_pct(float $base): int { return $base > 750 ? 20 : ($base > 300 ? 15 : 10); }
function com_eur(float $base): float { return round($base * com_pct($base) / 100, 2); }
function eur($n, int $d = 2): string { return number_format((float)$n, $d, ',', '.') . ' €'; }
function tel_link(string $t): string { $d = preg_replace('/[^\d+]/', '', $t); if ($d && $d[0] !== '+' && strlen($d) === 9) $d = '+34' . $d; return $d; }

// ---------- quién es ----------
$users = cget('usuarios', []);
function me(): ?array {
    global $users;
    if (is_admin()) return ['id' => 'pablo', 'nombre' => 'Pablo', 'admin' => true];
    $u = $_SESSION['comercial'] ?? null;
    if ($u && isset($users[$u]) && empty($users[$u]['desactivado'])) return ['id' => $u, 'nombre' => $users[$u]['nombre'], 'admin' => false];
    return null;
}
function uname(?string $id): string { global $users; if (!$id) return 'Sin asignar'; if ($id === 'pablo') return 'Pablo'; return $users[$id]['nombre'] ?? $id; }

// ---------- importar solicitudes de la web ----------
function csv_rows(string $file): array {
    if (!is_file($file)) return [];
    $out = []; $fp = fopen($file, 'r'); if (!$fp) return [];
    while (($r = fgetcsv($fp, 0, ';')) !== false) $out[] = array_map(fn($v) => preg_match("/^'[=+\-@]/", (string)$v) ? substr((string)$v, 1) : (string)$v, $r);
    fclose($fp); return $out;
}
function importar(): void {
    $leads = cget('leads', []); $n = 0; $borr = cget('eliminados', []);
    $base = hub_data_dir() . '/test-geo';
    foreach (csv_rows("$base/solicitudes-web.csv") as $r) {
        if (count($r) < 6) continue;
        [$f, $nom, $emp, $mail, $web, $serv] = $r; $msg = $r[6] ?? ''; $tel = $r[8] ?? '';
        if (stripos($nom, 'prueba') !== false) continue;
        $id = substr(sha1("web|$f|$mail"), 0, 10); if (isset($leads[$id]) || isset($borr[$id])) continue;
        $leads[$id] = ['id' => $id, 'fecha' => date('Y-m-d H:i', strtotime($f) ?: time()), 'origen' => str_contains($msg, 'diagnostico.html') ? 'Diagnóstico paso a paso' : 'Formulario de auditoría',
            'nombre' => $nom, 'empresa' => $emp, 'email' => $mail, 'telefono' => $tel, 'web' => $web, 'servicio' => $serv, 'mensaje' => $msg,
            'estado' => 'nuevo', 'asignado' => null, 'proxima' => null, 'venta' => null, 'acciones' => []]; $n++;
    }
    foreach (csv_rows("$base/solicitudes.csv") as $r) {
        if (count($r) < 6) continue;
        [$f, $nom, $mail, $tel, $neg, $web] = $r; $score = $r[6] ?? '';
        if (stripos($nom, 'prueba') !== false) continue;
        $id = substr(sha1("geo|$f|$mail"), 0, 10); if (isset($leads[$id]) || isset($borr[$id])) continue;
        $leads[$id] = ['id' => $id, 'fecha' => date('Y-m-d H:i', strtotime($f) ?: time()), 'origen' => 'Test GEO' . ($score !== '' ? " ($score/100)" : ''),
            'nombre' => $nom, 'empresa' => $neg, 'email' => $mail, 'telefono' => $tel, 'web' => $web, 'servicio' => 'Test GEO', 'mensaje' => '',
            'estado' => 'nuevo', 'asignado' => null, 'proxima' => null, 'venta' => null, 'acciones' => []]; $n++;
    }
    if ($n) cput('leads', $leads);
}

// ---------- acciones POST ----------
$err = ''; $ok = '';
$me = me();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = $_POST['act'] ?? '';
    if ($act === 'login') {
        $u = mb_strtolower(trim((string)($_POST['usuario'] ?? ''))); $p = (string)($_POST['pass'] ?? '');
        $fails = cget('fallos', []); $fk = $u ?: '-'; $fl = $fails[$fk] ?? ['n' => 0, 't' => 0];
        if ($fl['n'] >= 5 && time() - $fl['t'] < 900) $err = 'Demasiados intentos. Espera 15 minutos.';
        elseif (isset($users[$u]) && empty($users[$u]['desactivado']) && !empty($users[$u]['hash']) && password_verify($p, $users[$u]['hash'])) {
            unset($fails[$fk]); cput('fallos', $fails); session_regenerate_id(true); $_SESSION['comercial'] = $u; header('Location: ./'); exit;
        } else { $fails[$fk] = ['n' => $fl['n'] + 1, 't' => time()]; cput('fallos', $fails); $err = 'Usuario o contraseña incorrectos.'; }
    } elseif ($act === 'activar') {
        $tok = (string)($_POST['inv'] ?? ''); $h = hash('sha256', $tok); $p1 = (string)($_POST['pass'] ?? ''); $p2 = (string)($_POST['pass2'] ?? '');
        $uid = null; foreach ($users as $k => $u) if (!empty($u['inv']) && hash_equals($u['inv'], $h) && ($u['inv_exp'] ?? 0) > time()) $uid = $k;
        if (!$uid) $err = 'El enlace de invitación no es válido o ha caducado. Pide uno nuevo a Pablo.';
        elseif (strlen($p1) < 10) $err = 'La contraseña debe tener al menos 10 caracteres.';
        elseif ($p1 !== $p2) $err = 'Las contraseñas no coinciden.';
        else { $users[$uid]['hash'] = password_hash($p1, PASSWORD_DEFAULT); unset($users[$uid]['inv'], $users[$uid]['inv_exp']); $users[$uid]['activado'] = now(); cput('usuarios', $users);
            session_regenerate_id(true); $_SESSION['comercial'] = $uid; header('Location: ./'); exit; }
    } elseif ($act === 'salir') {
        unset($_SESSION['comercial']); header('Location: ./'); exit;
    } elseif ($me) {
        csrf_check();
        $leads = cget('leads', []);
        $id = (string)($_POST['id'] ?? ''); $L = $leads[$id] ?? null;
        $puede = fn($L) => $L && ($me['admin'] || $L['asignado'] === $me['id']);
        $clean = fn($k, $n = 500) => mb_substr(trim(strip_tags((string)($_POST[$k] ?? ''))), 0, $n);
        if ($act === 'accion' && $puede($L)) {
            $tipo = in_array($_POST['tipo'] ?? '', TIPOS, true) ? $_POST['tipo'] : 'Nota interna';
            $res = in_array($_POST['resultado'] ?? '', RESULTADOS, true) ? $_POST['resultado'] : '';
            $resumen = $clean('resumen', 3000);
            if ($resumen === '' && $res === '') $err = 'Escribe al menos el resultado o un resumen.';
            else {
                $L['acciones'][] = ['fecha' => now(), 'usuario' => $me['id'], 'tipo' => $tipo, 'resultado' => $res, 'resumen' => $resumen];
                $est = $_POST['estado'] ?? ''; if (isset(ESTADOS[$est])) $L['estado'] = $est;
                $pf = $clean('prox_fecha', 20); $pt = $clean('prox_texto', 200);
                $L['proxima'] = $pf ? ['fecha' => $pf, 'texto' => $pt ?: 'Volver a contactar'] : null;
                if ($L['estado'] === 'ganado') { $imp = (float)str_replace(',', '.', (string)($_POST['importe'] ?? '0')); $L['venta'] = ['cobrado' => $L['venta']['cobrado'] ?? null, 'importe' => $imp, 'servicios' => $clean('servicios', 300), 'fecha' => now(), 'usuario' => $L['asignado'] ?? $me['id']]; $L['proxima'] = null; }
                if ($L['estado'] === 'perdido') { $L['proxima'] = null; $L['motivo'] = $clean('motivo', 200); }
                $leads[$id] = $L; cput('leads', $leads); header("Location: ./?v=ficha&id=$id&ok=1"); exit;
            }
        } elseif ($act === 'cobro' && $puede($L)) {
            $con = $clean('concepto', 120); $imp = round((float)str_replace(',', '.', (string)($_POST['importe'] ?? '0')), 2);
            if ($con === '' || $imp < 1 || $imp > 5000) $err = 'Escribe el concepto y un importe entre 1 y 5.000 € (IVA incluido).';
            else { try {
                $nom = $con . ' · ' . ($L['empresa'] ?: $L['nombre']);
                $pr = stripe_post('prices', ['currency' => 'eur', 'unit_amount' => (int)round($imp * 100), 'product_data[name]' => mb_substr($nom, 0, 200), 'metadata[lead]' => $id]);
                $pl = stripe_post('payment_links', ['line_items[0][price]' => $pr['id'], 'line_items[0][quantity]' => 1,
                    'billing_address_collection' => 'required', 'tax_id_collection[enabled]' => 'true', 'phone_number_collection[enabled]' => 'true',
                    'restrictions[completed_sessions][limit]' => 1, 'managed_payments[enabled]' => 'false', 'metadata[lead]' => $id, 'metadata[comercial]' => $me['id'], 'metadata[concepto]' => mb_substr($con, 0, 200)]);
                $L['pagos'][] = ['fecha' => now(), 'usuario' => $me['id'], 'concepto' => $con, 'importe' => $imp, 'url' => $pl['url'], 'id' => $pl['id']];
                $L['acciones'][] = ['fecha' => now(), 'usuario' => $me['id'], 'tipo' => 'Nota interna', 'resultado' => '', 'resumen' => 'Enlace de pago creado: ' . $con . ' · ' . number_format($imp, 2, ',', '.') . ' € (IVA incl.)'];
                $leads[$id] = $L; cput('leads', $leads); header("Location: ./?v=ficha&id=$id&pago=1"); exit;
            } catch (Throwable $ex) { $err = $ex->getMessage(); } }
        } elseif ($me['admin'] && $act === 'cobrado' && $L && !empty($L['venta'])) {
            $on = ($_POST['v'] ?? '') === '1';
            $L['venta']['cobrado'] = $on ? now() : null;
            $L['acciones'][] = ['fecha' => now(), 'usuario' => $me['id'], 'tipo' => 'Nota interna', 'resultado' => '', 'resumen' => $on ? 'Cliente ha pagado todo. Comisión liberada: ' . eur(com_eur((float)$L['venta']['importe'])) : 'Cobro desmarcado: la comisión vuelve a pendiente.'];
            $leads[$id] = $L; cput('leads', $leads); header("Location: ./?v=ficha&id=$id"); exit;
        } elseif ($act === 'asignar' && $L) {
            $a = (string)($_POST['a'] ?? '');
            if (!$me['admin']) { http_response_code(403); exit('Solo Pablo asigna clientes.'); }
            $L['asignado'] = ($a === '' ? null : $a); $L['asignado_fecha'] = now();
            $leads[$id] = $L; cput('leads', $leads); header("Location: ./?v=ficha&id=$id"); exit;
        } elseif ($act === 'datos' && $puede($L)) {
            foreach (['nombre' => 80, 'empresa' => 120, 'telefono' => 25, 'email' => 120, 'web' => 200] as $k => $n) $L[$k] = $clean($k, $n);
            $leads[$id] = $L; cput('leads', $leads); header("Location: ./?v=ficha&id=$id"); exit;
        } elseif ($act === 'nuevo') {
            $nom = $clean('nombre', 80); $tel = $clean('telefono', 25);
            if ($nom === '' || $tel === '') $err = 'Nombre y teléfono son obligatorios.';
            else { $nid = substr(sha1('m|' . microtime() . random_int(0, 1 << 30)), 0, 10);
                $leads[$nid] = ['id' => $nid, 'fecha' => now(), 'origen' => 'Alta manual (' . $me['nombre'] . ')', 'nombre' => $nom, 'empresa' => $clean('empresa', 120), 'email' => $clean('email', 120),
                    'telefono' => $tel, 'web' => $clean('web', 200), 'servicio' => $clean('servicio', 120), 'mensaje' => $clean('mensaje', 1500), 'estado' => 'nuevo',
                    'asignado' => $me['admin'] ? null : $me['id'], 'proxima' => null, 'venta' => null, 'acciones' => []];
                cput('leads', $leads); header("Location: ./?v=ficha&id=$nid"); exit; }
        } elseif ($me['admin'] && $act === 'invitar') {
            $nom = $clean('nombre', 60); $uid = mb_strtolower(preg_replace('/[^a-z0-9]/i', '', iconv('UTF-8', 'ASCII//TRANSLIT', $clean('usuario', 30)) ?: ''));
            if ($nom === '' || $uid === '' || $uid === 'pablo') $err = 'Escribe un nombre y un usuario válidos.';
            else { $tok = bin2hex(random_bytes(20));
                $users[$uid] = array_merge($users[$uid] ?? [], ['nombre' => $nom, 'creado' => $users[$uid]['creado'] ?? now(), 'inv' => hash('sha256', $tok), 'inv_exp' => time() + 7 * 86400]);
                unset($users[$uid]['desactivado']); cput('usuarios', $users);
                $_SESSION['inv_link'] = ['uid' => $uid, 'url' => 'https://' . $_SERVER['HTTP_HOST'] . dirname($_SERVER['SCRIPT_NAME']) . '/?inv=' . $tok];
                header('Location: ./?v=equipo'); exit; }
        } elseif ($me['admin'] && $act === 'eliminar' && $L) {
            $borr = cget('eliminados', []); $L['eliminado'] = now(); $borr[$id] = $L; cput('eliminados', $borr);
            unset($leads[$id]); cput('leads', $leads); header('Location: ./?v=lista&del=1'); exit;
        } elseif ($me['admin'] && $act === 'restaurar') {
            $borr = cget('eliminados', []);
            if (isset($borr[$id]) && empty($borr[$id]['purgado'])) { $R = $borr[$id]; unset($R['eliminado'], $borr[$id]); $leads[$id] = $R; cput('leads', $leads); cput('eliminados', $borr); }
            header("Location: ./?v=ficha&id=$id"); exit;
        } elseif ($me['admin'] && $act === 'vaciar') {
            $borr = cget('eliminados', []); foreach ($borr as $k => $x) $borr[$k] = ['eliminado' => $x['eliminado'] ?? now(), 'purgado' => true];
            cput('eliminados', $borr); header('Location: ./?v=papelera'); exit;
        } elseif ($me['admin'] && $act === 'desactivar') {
            $uid = (string)($_POST['uid'] ?? ''); if (isset($users[$uid])) { $users[$uid]['desactivado'] = true; unset($users[$uid]['hash'], $users[$uid]['inv']); cput('usuarios', $users); }
            header('Location: ./?v=equipo'); exit;
        }
    }
}
$me = me();
$v = $_GET['v'] ?? 'lista';
if ($me) { importar(); $leads = cget('leads', []); }

// ---------- vista ----------
?><!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title>Hub comercial · innovAI</title>
<link rel="icon" href="/img/logo-innovai.svg">
<style>
@font-face{font-family:Figtree;src:url(/fonts/Figtree-var.woff2) format("woff2");font-weight:300 900}
:root{--ink:#16202E;--mut:#4B5563;--soft:#6B7280;--bg:#FAFAF7;--line:rgba(22,32,46,.12);--acc:#C2410C}
*{box-sizing:border-box;margin:0;padding:0}body{font-family:Figtree,system-ui,sans-serif;background:var(--bg);color:var(--ink);font-size:15px;line-height:1.45}
a{color:inherit}header{background:#16202E;color:#fff}.hd{max-width:1180px;margin:0 auto;padding:12px 18px;display:flex;align-items:center;gap:18px;flex-wrap:wrap}
.hd b{font-size:17px}.hd b span{color:#F08A5D}.nav{display:flex;gap:4px;flex-wrap:wrap;flex:1}.nav a{color:#C9D1DC;text-decoration:none;padding:7px 12px;border-radius:9px;font-weight:600;font-size:14px}
.nav a.on,.nav a:hover{background:rgba(255,255,255,.1);color:#fff}.who{font-size:13px;color:#C9D1DC;display:flex;gap:10px;align-items:center}
.who button{background:none;border:1px solid rgba(255,255,255,.25);color:#fff;border-radius:8px;padding:5px 10px;font:inherit;font-size:13px;cursor:pointer}
main{max-width:1180px;margin:0 auto;padding:22px 18px 60px}h1{font-size:24px;letter-spacing:-.02em;margin-bottom:4px}.sub{color:var(--mut);margin-bottom:18px}
.card{background:#fff;border:1px solid var(--line);border-radius:14px;padding:18px;box-shadow:0 1px 2px rgba(16,24,40,.04)}
.grid{display:grid;gap:14px}.g4{grid-template-columns:repeat(auto-fit,minmax(170px,1fr))}.g2{grid-template-columns:1.1fr .9fr}@media(max-width:860px){.g2{grid-template-columns:1fr}}
.kpi b{display:block;font-size:28px;letter-spacing:-.03em}.kpi span{color:var(--soft);font-size:13px}
table{width:100%;border-collapse:collapse;background:#fff}th{text-align:left;font-size:12px;letter-spacing:.08em;text-transform:uppercase;color:var(--soft);padding:10px 12px;border-bottom:1px solid var(--line);background:#F6F5F1}
td{padding:11px 12px;border-bottom:1px solid var(--line);vertical-align:top}tr:hover td{background:#FCFBF8}.tw{border:1px solid var(--line);border-radius:14px;overflow:auto}
.pill{display:inline-block;padding:3px 9px;border-radius:20px;font-size:12px;font-weight:700;color:#fff;white-space:nowrap}
.tag{display:inline-block;padding:2px 8px;border-radius:6px;font-size:12px;background:#F3F2EE;color:var(--mut)}
.late{color:#B91C1C;font-weight:700}.today{color:#C2410C;font-weight:700}
.filters{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px}.filters a{padding:6px 12px;border-radius:20px;border:1px solid var(--line);text-decoration:none;font-size:13px;font-weight:600;background:#fff}.filters a.on{background:var(--ink);color:#fff;border-color:var(--ink)}
label{display:block;font-size:13px;font-weight:600;color:var(--mut);margin:10px 0 4px}input,select,textarea{width:100%;font:inherit;padding:10px 12px;border:1px solid var(--line);border-radius:10px;background:#fff;color:var(--ink)}
textarea{min-height:110px;resize:vertical}.row2{display:grid;grid-template-columns:1fr 1fr;gap:10px}@media(max-width:560px){.row2{grid-template-columns:1fr}}
.btn{display:inline-flex;align-items:center;gap:6px;background:var(--ink);color:#fff;border:0;border-radius:10px;padding:11px 18px;font:inherit;font-weight:700;cursor:pointer;text-decoration:none}
.btn.s{background:#fff;color:var(--ink);border:1px solid var(--line)}.btn.o{background:var(--acc)}.btns{display:flex;gap:8px;flex-wrap:wrap;margin-top:12px}
.msg{padding:10px 14px;border-radius:10px;margin-bottom:14px;font-weight:600}.msg.err{background:#FEE2E2;color:#991B1B}.msg.ok{background:#DCFCE7;color:#166534}
.tl{list-style:none;border-left:2px solid var(--line);margin-left:6px}.tl li{position:relative;padding:0 0 16px 16px}.tl li:before{content:"";position:absolute;left:-6px;top:5px;width:10px;height:10px;border-radius:50%;background:var(--acc)}
.tl .m{font-size:12px;color:var(--soft)}.tl p{white-space:pre-wrap;margin-top:3px}dl{display:grid;grid-template-columns:110px 1fr;gap:6px 10px;font-size:14px}dt{color:var(--soft)}dd{word-break:break-word}
.box-login{max-width:400px;margin:60px auto}.hint{font-size:12px;color:var(--soft);margin-top:6px}.copy{font-family:ui-monospace,monospace;font-size:12px;word-break:break-all;background:#F3F2EE;padding:10px;border-radius:8px;margin-top:8px}
.tip{background:#FFF4EC;border:1px solid rgba(194,65,12,.2);border-radius:12px;padding:12px 14px;font-size:14px;margin-bottom:14px}
</style></head><body>
<?php if (!$me):
    $inv = (string)($_GET['inv'] ?? $_POST['inv'] ?? ''); ?>
<main><div class="card box-login">
  <h1 style="margin-bottom:12px">Hub comercial <span style="color:var(--acc)">innovAI</span></h1>
  <?php if ($err): ?><div class="msg err"><?= e($err) ?></div><?php endif; ?>
  <?php if ($inv): ?>
    <p class="sub">Bienvenido. Crea tu contraseña para entrar (mínimo 10 caracteres). Guárdala en tu móvil o en el navegador.</p>
    <form method="post"><input type="hidden" name="act" value="activar"><input type="hidden" name="inv" value="<?= e($inv) ?>">
      <label>Contraseña nueva</label><input type="password" name="pass" required minlength="10" autocomplete="new-password">
      <label>Repítela</label><input type="password" name="pass2" required minlength="10" autocomplete="new-password">
      <div class="btns"><button class="btn">Crear contraseña y entrar</button></div></form>
  <?php else: ?>
    <form method="post"><input type="hidden" name="act" value="login">
      <label>Usuario</label><input name="usuario" autocomplete="username" autocapitalize="none" required>
      <label>Contraseña</label><input type="password" name="pass" autocomplete="current-password" required>
      <div class="btns"><button class="btn">Entrar</button></div></form>
    <p class="hint" style="margin-top:14px">¿Eres Pablo? Entra primero en el <a href="/hub/">hub de innovAI</a> y vuelve aquí.</p>
  <?php endif; ?>
</div></main>
<?php else:
    $csrf = csrf();
    $hoy = date('Y-m-d');
    $mios = fn($L) => $me['admin'] || $L['asignado'] === $me['id'];
    $estp = fn($k) => '<span class="pill" style="background:' . (ESTADOS[$k][1] ?? '#666') . '">' . e(ESTADOS[$k][0] ?? $k) . '</span>';
    $prox = function ($L) use ($hoy) { if (empty($L['proxima']['fecha'])) return ''; $f = substr($L['proxima']['fecha'], 0, 10); $c = $f < $hoy ? 'late' : ($f === $hoy ? 'today' : ''); return '<span class="' . $c . '">' . e(dia($f)) . '</span> · ' . e($L['proxima']['texto']); };
    uasort($leads, fn($a, $b) => strcmp($b['fecha'], $a['fecha']));
    $nav = ['lista' => 'Clientes', 'hoy' => 'Mis tareas', 'nuevo' => '+ Nuevo', 'panel' => 'Resultados'] + ($me['admin'] ? ['equipo' => 'Equipo', 'papelera' => 'Papelera'] : []); ?>
<header><div class="hd"><b>innov<span>AI</span> · comercial</b><nav class="nav"><?php foreach ($nav as $k => $t): ?><a class="<?= ($v === $k || ($v === 'ficha' && $k === 'lista')) ? 'on' : '' ?>" href="./?v=<?= $k ?>"><?= e($t) ?></a><?php endforeach; ?></nav>
<div class="who"><?= e($me['nombre']) ?><?php if (!$me['admin']): ?><form method="post"><input type="hidden" name="act" value="salir"><button>Salir</button></form><?php endif; ?></div></div></header>
<main>
<?php if ($err): ?><div class="msg err"><?= e($err) ?></div><?php endif; ?>
<?php if (!empty($_GET['ok'])): ?><div class="msg ok">Guardado.</div><?php endif; ?>
<?php if (!empty($_GET['del'])): ?><div class="msg ok">Cliente eliminado. Puedes recuperarlo desde la Papelera.</div><?php endif; ?>

<?php if ($v === 'lista' || $v === 'hoy'):
    $f = $_GET['f'] ?? ($me['admin'] ? 'todos' : 'mios');
    $rows = array_filter($leads, function ($L) use ($f, $me, $v, $hoy) {
        if ($v === 'hoy') return ($L['asignado'] === $me['id'] || ($me['admin'] && $L['asignado'])) && !empty($L['proxima']['fecha']) && substr($L['proxima']['fecha'], 0, 10) <= $hoy && !in_array($L['estado'], ['ganado', 'perdido'], true);
        if (!$me['admin'] && $L['asignado'] !== $me['id']) return false;
        if ($f === 'mios') return $L['asignado'] === $me['id'];
        if ($f === 'libres') return $L['asignado'] === null;
        if (isset(ESTADOS[$f])) return $L['estado'] === $f;
        return true;
    });
    $libres = count(array_filter($leads, fn($L) => $L['asignado'] === null && $L['estado'] === 'nuevo')); ?>
  <h1><?= $v === 'hoy' ? 'Mis tareas de hoy' : 'Clientes' ?></h1>
  <p class="sub"><?= $v === 'hoy' ? 'Llamadas y seguimientos con fecha de hoy o atrasados.' : ($me['admin'] ? 'Todas las solicitudes de la web entran aquí solas. Asígnalas a cada comercial desde su ficha.' : 'Estos son los clientes que te ha asignado Pablo. Registra cada llamada al terminarla.') ?></p>
  <?php if ($v === 'lista' && $libres && $me['admin']): ?><div class="tip">Hay <b><?= $libres ?></b> solicitud<?= $libres > 1 ? 'es' : '' ?> nueva<?= $libres > 1 ? 's' : '' ?> sin asignar. <a href="./?v=lista&f=libres"><b>Asignar →</b></a></div><?php endif; ?>
  <?php if ($v === 'lista'): ?><div class="filters">
    <?php foreach (($me['admin'] ? ['todos' => 'Todos', 'libres' => 'Sin asignar'] : ['mios' => 'Mis clientes']) + array_map(fn($x) => $x[0], ESTADOS) as $k => $t): ?><a class="<?= $f === $k ? 'on' : '' ?>" href="./?v=lista&f=<?= $k ?>"><?= e($t) ?></a><?php endforeach; ?></div><?php endif; ?>
  <div class="tw"><table><thead><tr><th>Cliente</th><th>Teléfono</th><th>Estado</th><th>Comercial</th><th>Próxima acción</th><th>Entró</th></tr></thead><tbody>
  <?php foreach ($rows as $L): ?><tr>
    <td><a href="./?v=ficha&id=<?= e($L['id']) ?>"><b><?= e($L['nombre']) ?></b></a><br><span class="tag"><?= e($L['empresa'] ?: $L['web'] ?: '—') ?></span></td>
    <td><a href="tel:<?= e(tel_link($L['telefono'])) ?>"><?= e($L['telefono'] ?: '—') ?></a></td>
    <td><?= $estp($L['estado']) ?></td><td><?= e(uname($L['asignado'])) ?></td><td><?= $prox($L) ?: '<span class="hint">—</span>' ?></td><td class="hint"><?= e(fecha($L['fecha'])) ?><br><?= e($L['origen']) ?></td></tr>
  <?php endforeach; if (!$rows): ?><tr><td colspan="6" class="hint" style="padding:22px">No hay nada aquí ahora mismo.</td></tr><?php endif; ?>
  </tbody></table></div>

<?php elseif ($v === 'ficha' && isset($leads[$_GET['id'] ?? '']) && ($me['admin'] || $leads[$_GET['id']]['asignado'] === $me['id'])):
    $L = $leads[$_GET['id']]; $edit = $mios($L); $wa = tel_link($L['telefono']); ?>
  <p class="hint"><a href="./?v=lista">← Volver</a></p>
  <h1><?= e($L['nombre']) ?> <span style="font-weight:500;color:var(--soft)">· <?= e($L['empresa'] ?: '—') ?></span></h1>
  <p class="sub"><?= $estp($L['estado']) ?> &nbsp; <?= e($L['origen']) ?> · entró el <?= e(fecha($L['fecha'])) ?> · Comercial: <b><?= e(uname($L['asignado'])) ?></b></p>
  <div class="btns" style="margin:-6px 0 18px">
    <?php if ($L['telefono']): ?><a class="btn o" href="tel:<?= e($wa) ?>">📞 Llamar</a><a class="btn s" target="_blank" rel="noopener" href="https://wa.me/<?= e(ltrim($wa, '+')) ?>">WhatsApp</a><?php endif; ?>
    <?php if ($L['email']): ?><a class="btn s" href="mailto:<?= e($L['email']) ?>">Correo</a><?php endif; ?>
    <?php if ($me['admin']): ?><form method="post" style="display:flex;gap:6px"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="act" value="asignar"><input type="hidden" name="id" value="<?= e($L['id']) ?>">
      <select name="a" style="width:auto"><option value="">Sin asignar</option><?php foreach ($users as $k => $u) if (empty($u['desactivado'])): ?><option value="<?= e($k) ?>" <?= $L['asignado'] === $k ? 'selected' : '' ?>><?= e($u['nombre']) ?></option><?php endif; ?></select><button class="btn s">Asignar</button></form><?php endif; ?>
    <?php if ($me['admin']): ?><form method="post" onsubmit="return confirm('¿Eliminar a <?= e(addslashes($L['nombre'])) ?>? Irá a la Papelera y podrás recuperarlo.')"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="act" value="eliminar"><input type="hidden" name="id" value="<?= e($L['id']) ?>"><button class="btn s" style="color:#B91C1C">Eliminar cliente</button></form><?php endif; ?>
  </div>
  <div class="grid g2">
    <div>
      <?php if ($edit): ?><div class="card" style="margin-bottom:14px"><h3 style="margin-bottom:4px">Registrar acción</h3><p class="hint">Apunta cada llamada o mensaje justo al terminar. Lo importante: qué ha dicho el cliente y cuál es el siguiente paso.</p>
      <form method="post"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="act" value="accion"><input type="hidden" name="id" value="<?= e($L['id']) ?>">
        <div class="row2"><div><label>Qué has hecho</label><select name="tipo"><?php foreach (TIPOS as $t): ?><option><?= e($t) ?></option><?php endforeach; ?></select></div>
        <div><label>Resultado</label><select name="resultado"><option value="">—</option><?php foreach (RESULTADOS as $t): ?><option><?= e($t) ?></option><?php endforeach; ?></select></div></div>
        <label>Resumen: qué ha dicho el cliente</label><textarea name="resumen" placeholder="Ej.: Tiene peluquería en Ontinyent, web antigua en Wix. Le interesa salir en Google. Pide precio de web profesional. Decide con su socia."></textarea>
        <div class="row2"><div><label>Nuevo estado</label><select name="estado" id="est"><?php foreach (ESTADOS as $k => $x): ?><option value="<?= $k ?>" <?= $L['estado'] === $k ? 'selected' : '' ?>><?= e($x[0]) ?></option><?php endforeach; ?></select></div>
        <div><label>Próxima acción (fecha)</label><input type="date" name="prox_fecha" value="<?= e(substr($L['proxima']['fecha'] ?? '', 0, 10)) ?>"></div></div>
        <label>¿Qué toca hacer?</label><input name="prox_texto" placeholder="Ej.: Llamada 2 con la propuesta" value="<?= e($L['proxima']['texto'] ?? '') ?>">
        <div id="win" style="display:none"><div class="row2"><div><label>Importe vendido (€, sin IVA)</label><input name="importe" id="impv" inputmode="decimal" placeholder="552"><div class="hint" id="comv"></div></div><div><label>Qué ha contratado</label><input name="servicios" placeholder="Web Profesional + soporte NFC"></div></div></div>
        <div id="lost" style="display:none"><label>Motivo de pérdida</label><input name="motivo" placeholder="Precio, ya tiene proveedor, no contesta…"></div>
        <div class="btns"><button class="btn">Guardar</button></div></form></div><?php endif; ?>
      <?php if ($edit): ?><div class="card" style="margin-bottom:14px"><h3 style="margin-bottom:4px">Enlace de pago</h3><p class="hint">Crea un enlace para que pague con tarjeta o Bizum. Sirve para un solo pago y el dinero va directo a la cuenta de innovAI. Le pedirá sus datos de facturación.</p>
      <form method="post"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="act" value="cobro"><input type="hidden" name="id" value="<?= e($L['id']) ?>">
        <div class="row2"><div><label>Concepto</label><input name="concepto" placeholder="50 % Pack Presencia" required></div><div><label>Importe (€, IVA incluido)</label><input name="importe" inputmode="decimal" placeholder="178,48" required></div></div>
        <div class="btns"><button class="btn o">Crear enlace de pago</button></div></form>
        <?php if (!empty($L['pagos'])): ?><ul class="tl" style="margin-top:12px"><?php foreach (array_reverse($L['pagos']) as $i => $pg): $msg = 'Hola ' . $L['nombre'] . ', aquí tienes el enlace para el pago de «' . $pg['concepto'] . '» (' . number_format($pg['importe'], 2, ',', '.') . ' €). Puedes pagar con tarjeta o Bizum: ' . $pg['url']; ?>
          <li><div class="m"><?= e(fecha($pg['fecha'])) ?> · <?= e(uname($pg['usuario'])) ?> · <b><?= e(number_format($pg['importe'], 2, ',', '.')) ?> €</b> · <?= e($pg['concepto']) ?></div>
          <div class="copy" id="pg<?= $i ?>" style="margin:6px 0;word-break:break-all"><?= e($pg['url']) ?></div>
          <div class="btns"><button type="button" class="btn s" onclick="navigator.clipboard.writeText(document.getElementById('pg<?= $i ?>').textContent);this.textContent='Copiado'">Copiar enlace</button>
          <?php if ($L['telefono']): ?><a class="btn s" target="_blank" rel="noopener" href="https://wa.me/<?= e(ltrim($wa, '+')) ?>?text=<?= e(rawurlencode($msg)) ?>">Enviar por WhatsApp</a><?php endif; ?></div></li>
        <?php endforeach; ?></ul><?php endif; ?></div><?php endif; ?>
      <div class="card"><h3 style="margin-bottom:12px">Historial</h3>
        <?php if (!$L['acciones']): ?><p class="hint">Todavía no hay acciones. La primera: llamarle hoy.</p><?php else: ?><ul class="tl"><?php foreach (array_reverse($L['acciones']) as $a): ?>
          <li><div class="m"><?= e(fecha($a['fecha'])) ?> · <?= e(uname($a['usuario'])) ?> · <b><?= e($a['tipo']) ?></b><?= $a['resultado'] ? ' · ' . e($a['resultado']) : '' ?></div><?php if ($a['resumen']): ?><p><?= e($a['resumen']) ?></p><?php endif; ?></li>
        <?php endforeach; ?></ul><?php endif; ?></div>
    </div>
    <div>
      <div class="card" style="margin-bottom:14px"><h3 style="margin-bottom:10px">Datos</h3><dl>
        <dt>Teléfono</dt><dd><a href="tel:<?= e($wa) ?>"><?= e($L['telefono'] ?: '—') ?></a></dd><dt>Email</dt><dd><?= e($L['email'] ?: '—') ?></dd>
        <dt>Web</dt><dd><?= $L['web'] ? '<a target="_blank" rel="noopener" href="' . e(preg_match('#^https?://#', $L['web']) ? $L['web'] : 'https://' . $L['web']) . '">' . e($L['web']) . '</a>' : 'No tiene' ?></dd>
        <dt>Le interesa</dt><dd><?= e($L['servicio'] ?: '—') ?></dd><dt>Mensaje</dt><dd style="white-space:pre-wrap"><?= e($L['mensaje'] ?: '—') ?></dd>
        <?php if ($L['proxima']): ?><dt>Próxima</dt><dd><?= $prox($L) ?></dd><?php endif; ?>
        <?php if ($L['venta']): ?><dt>Venta</dt><dd><b><?= e(eur($L['venta']['importe'])) ?></b> sin IVA · <?= e($L['venta']['servicios']) ?></dd>
        <dt>Comisión</dt><dd><b><?= e(eur(com_eur((float)$L['venta']['importe']))) ?></b> (<?= com_pct((float)$L['venta']['importe']) ?> %) · <?= e(uname($L['venta']['usuario'] ?? $L['asignado'])) ?><br>
          <?php if (!empty($L['venta']['cobrado'])): ?><span style="color:#15803D;font-weight:700">✓ Cobrada: el cliente pagó todo el <?= e(dia($L['venta']['cobrado'])) ?></span><?php else: ?><span style="color:#B45309;font-weight:700">Pendiente: se cobra cuando el cliente haya pagado todo</span><?php endif; ?>
          <?php if ($me['admin']): ?><form method="post" style="margin-top:6px"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="act" value="cobrado"><input type="hidden" name="id" value="<?= e($L['id']) ?>"><input type="hidden" name="v" value="<?= empty($L['venta']['cobrado']) ? '1' : '0' ?>"><button class="btn s"><?= empty($L['venta']['cobrado']) ? 'Marcar: el cliente ha pagado todo' : 'Desmarcar cobro' ?></button></form><?php endif; ?></dd><?php endif; ?>
        <?php if (!empty($L['motivo'])): ?><dt>Perdido por</dt><dd><?= e($L['motivo']) ?></dd><?php endif; ?></dl>
        <?php if ($edit): ?><details style="margin-top:12px"><summary class="hint" style="cursor:pointer">Corregir datos</summary><form method="post"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="act" value="datos"><input type="hidden" name="id" value="<?= e($L['id']) ?>">
          <?php foreach (['nombre' => 'Nombre', 'empresa' => 'Empresa', 'telefono' => 'Teléfono', 'email' => 'Email', 'web' => 'Web'] as $k => $t): ?><label><?= $t ?></label><input name="<?= $k ?>" value="<?= e($L[$k]) ?>"><?php endforeach; ?>
          <div class="btns"><button class="btn s">Guardar datos</button></div></form></details><?php endif; ?></div>
      <div class="card"><h3 style="margin-bottom:8px">Cómo trabajar este cliente</h3><ol style="padding-left:18px;font-size:14px;color:var(--mut)">
        <li><b>Llamada 1 (hoy):</b> preséntate, cuéntale que su diagnóstico está en marcha y pregúntale por su negocio. Estado: «Llamada 1 hecha».</li>
        <li><b>Envía la auditoría</b> que te pasa Pablo por correo. Estado: «Auditoría enviada». Pon fecha para la llamada 2.</li>
        <li><b>Llamada 2 (24–48 h):</b> repasa la auditoría y propón el precio del guion. Envía la propuesta. Estado: «Propuesta enviada».</li>
        <li><b>Cierra:</b> «Ganado» con importe, o «Perdido» con el motivo.</li></ol></div>
    </div>
  </div>
  <script>const s=document.getElementById('est');if(s){const f=()=>{document.getElementById('win').style.display=s.value==='ganado'?'block':'none';document.getElementById('lost').style.display=s.value==='perdido'?'block':'none'};s.addEventListener('change',f);f();}
const iv=document.getElementById('impv');if(iv){const c=()=>{const b=(v=>parseFloat(v.includes(',')?v.replace(/\./g,'').replace(',','.'):v))(iv.value||'')||0;const p=b>750?20:(b>300?15:10);document.getElementById('comv').textContent=b?('Tu comisión: '+(b*p/100).toLocaleString('es-ES',{minimumFractionDigits:2,maximumFractionDigits:2})+' € ('+p+' %)'):'';};iv.addEventListener('input',c);}</script>

<?php elseif ($v === 'nuevo'): ?>
  <h1>Nuevo cliente</h1><p class="sub">Para clientes que te llegan por teléfono, WhatsApp, recomendación o puerta fría.</p>
  <div class="card" style="max-width:640px"><form method="post"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="act" value="nuevo">
    <div class="row2"><div><label>Nombre *</label><input name="nombre" required></div><div><label>Teléfono *</label><input name="telefono" type="tel" required></div></div>
    <div class="row2"><div><label>Empresa</label><input name="empresa"></div><div><label>Email</label><input name="email" type="email"></div></div>
    <div class="row2"><div><label>Web</label><input name="web"></div><div><label>Qué le interesa</label><input name="servicio" placeholder="Web, Google, NFC…"></div></div>
    <label>Notas</label><textarea name="mensaje"></textarea><div class="btns"><button class="btn">Crear cliente</button></div></form></div>

<?php elseif ($v === 'panel'):
    $mes = date('Y-m'); $ppl = array_merge($me['admin'] ? array_keys(array_filter($users, fn($u) => empty($u['desactivado']))) : [$me['id']]);
    $st = function ($uid) use ($leads, $mes) { $r = ['asig' => 0, 'llam' => 0, 'llamMes' => 0, 'prop' => 0, 'gan' => 0, 'perd' => 0, 'eur' => 0.0, 'eurMes' => 0.0, 'com' => 0.0, 'comMes' => 0.0, 'pend' => 0.0, 'late' => 0];
        foreach ($leads as $L) {
            foreach ($L['acciones'] as $a) if ($a['usuario'] === $uid && in_array($a['tipo'], ['Llamada', 'Reunión (Meet)', 'Visita'], true)) { $r['llam']++; if (str_starts_with($a['fecha'], $mes)) $r['llamMes']++; }
            if ($L['asignado'] !== $uid) continue; $r['asig']++;
            if (in_array($L['estado'], ['propuesta', 'negociando'], true)) $r['prop']++;
            if ($L['estado'] === 'ganado') { $r['gan']++; $b = (float)($L['venta']['importe'] ?? 0); $r['eur'] += $b; if (str_starts_with($L['venta']['fecha'] ?? '', $mes)) $r['eurMes'] += $b;
                if (!empty($L['venta']['cobrado'])) { $r['com'] += com_eur($b); if (str_starts_with($L['venta']['cobrado'], $mes)) $r['comMes'] += com_eur($b); } else $r['pend'] += com_eur($b); }
            if ($L['estado'] === 'perdido') $r['perd']++;
            if (!empty($L['proxima']['fecha']) && substr($L['proxima']['fecha'], 0, 10) < date('Y-m-d') && !in_array($L['estado'], ['ganado', 'perdido'], true)) $r['late']++;
        } return $r; };
    $tot = count($leads); $libres = count(array_filter($leads, fn($L) => $L['asignado'] === null)); $gan = array_filter($leads, fn($L) => $L['estado'] === 'ganado'); ?>
  <h1>Resultados</h1><p class="sub">Mes en curso: <?= e(date('m/Y')) ?>.</p>
  <?php if ($me['admin']): ?><div class="grid g4" style="margin-bottom:18px">
    <div class="card kpi"><b><?= $tot ?></b><span>Solicitudes totales</span></div><div class="card kpi"><b><?= $libres ?></b><span>Sin asignar</span></div>
    <div class="card kpi"><b><?= count($gan) ?></b><span>Ventas cerradas</span></div><div class="card kpi"><b><?= e(number_format(array_sum(array_map(fn($L) => (float)($L['venta']['importe'] ?? 0), $gan)), 0, ',', '.')) ?> €</b><span>Facturado (sin IVA)</span></div></div><?php endif; ?>
  <div class="tw"><table><thead><tr><th>Comercial</th><th>Clientes</th><th>Llamadas (mes)</th><th>Propuestas abiertas</th><th>Ganados</th><th>Perdidos</th><th>Conversión</th><th>Vendido (mes / total)</th><th>Comisión a cobrar (mes / total)</th><th>Comisión pendiente</th><th>Atrasados</th></tr></thead><tbody>
  <?php foreach ($ppl as $uid): $r = $st($uid); $cerr = $r['gan'] + $r['perd']; ?><tr><td><b><?= e(uname($uid)) ?></b></td><td><?= $r['asig'] ?></td><td><?= $r['llamMes'] ?> <span class="hint">(<?= $r['llam'] ?>)</span></td><td><?= $r['prop'] ?></td><td><?= $r['gan'] ?></td><td><?= $r['perd'] ?></td>
    <td><?= $cerr ? round($r['gan'] / $cerr * 100) . ' %' : '—' ?></td><td><?= e(number_format($r['eurMes'], 0, ',', '.')) ?> € / <?= e(number_format($r['eur'], 0, ',', '.')) ?> €</td><td><b><?= e(eur($r['comMes'])) ?></b> / <?= e(eur($r['com'])) ?></td><td class="hint"><?= e(eur($r['pend'])) ?></td><td class="<?= $r['late'] ? 'late' : '' ?>"><?= $r['late'] ?></td></tr><?php endforeach;
  if (!$ppl): ?><tr><td colspan="11" class="hint" style="padding:22px">Aún no hay comerciales. Invítalos desde «Equipo».</td></tr><?php endif; ?></tbody></table></div>
  <?php $vm = array_filter($leads, fn($L) => $L['estado'] === 'ganado' && (empty($L['venta']['cobrado']) || str_starts_with($L['venta']['cobrado'], $mes) || str_starts_with($L['venta']['fecha'] ?? '', $mes)) && ($me['admin'] || ($L['venta']['usuario'] ?? $L['asignado']) === $me['id'])); usort($vm, fn($a, $b) => strcmp($b['venta']['fecha'], $a['venta']['fecha'])); ?>
  <div class="grid g2" style="margin-top:18px">
  <div class="card"><h3 style="margin-bottom:4px">Ventas y comisiones</h3><p class="hint" style="margin-bottom:10px">Ventas de este mes y las que siguen pendientes. La comisión se cobra cuando el cliente ha pagado todo.</p>
    <?php if (!$vm): ?><p class="hint">Aún no hay ventas este mes. Cuando marques un cliente como «Ganado» con su importe, aparecerá aquí con su comisión.</p><?php else: ?>
    <div class="tw"><table><thead><tr><th>Fecha</th><th>Cliente</th><?php if ($me['admin']): ?><th>Comercial</th><?php endif; ?><th>Venta sin IVA</th><th>%</th><th>Comisión</th><th>Estado</th></tr></thead><tbody>
    <?php foreach ($vm as $L): $b = (float)$L['venta']['importe']; ?><tr><td><?= e(dia($L['venta']['fecha'])) ?></td><td><a href="./?v=ficha&id=<?= e($L['id']) ?>"><?= e($L['empresa'] ?: $L['nombre']) ?></a></td><?php if ($me['admin']): ?><td><?= e(uname($L['venta']['usuario'] ?? $L['asignado'])) ?></td><?php endif; ?><td><?= e(eur($b)) ?></td><td><?= com_pct($b) ?> %</td><td><b><?= e(eur(com_eur($b))) ?></b></td><td><?= !empty($L['venta']['cobrado']) ? '<span style="color:#15803D;font-weight:700">Cobrada ' . e(dia($L['venta']['cobrado'])) . '</span>' : '<span style="color:#B45309;font-weight:700">Pendiente de pago del cliente</span>' ?></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?></div>
  <div class="card"><h3 style="margin-bottom:6px">Calcula tu comisión</h3><p class="hint">Se calcula por cada venta, sobre el importe sin IVA, y se cobra cuando el cliente ha pagado todo.</p>
    <ul style="font-size:14px;color:var(--mut);padding-left:18px;margin:10px 0"><li>Hasta 300 € → <b>10 %</b></li><li>Más de 300 € → <b>15 %</b></li><li>Más de 750 € → <b>20 %</b></li></ul>
    <label>Importe de la venta (€, sin IVA)</label><input id="cbase" inputmode="decimal" placeholder="550">
    <div id="cres" style="margin-top:10px;font-size:20px;font-weight:700"></div></div></div>
  <script>const cb=document.getElementById('cbase');cb.addEventListener('input',()=>{const b=(v=>parseFloat(v.includes(',')?v.replace(/\./g,'').replace(',','.'):v))(cb.value||'')||0;const p=b>750?20:(b>300?15:10);document.getElementById('cres').textContent=b?((b*p/100).toLocaleString('es-ES',{minimumFractionDigits:2,maximumFractionDigits:2})+' € de comisión ('+p+' %)'):'';});</script>

<?php elseif ($v === 'equipo' && $me['admin']):
    $link = $_SESSION['inv_link'] ?? null; unset($_SESSION['inv_link']); ?>
  <h1>Equipo</h1><p class="sub">Invita a tus comerciales. Cada uno crea su propia contraseña con el enlace (caduca en 7 días). Tú no la ves nunca.</p>
  <?php if ($link): ?><div class="card" style="margin-bottom:14px;border-color:rgba(21,128,61,.35)"><b>Invitación creada para «<?= e($link['uid']) ?>».</b> Envíale este enlace por WhatsApp (solo sirve una vez):
    <div class="copy" id="lk"><?= e($link['url']) ?></div><div class="btns"><button class="btn s" onclick="navigator.clipboard.writeText(document.getElementById('lk').textContent);this.textContent='Copiado'">Copiar enlace</button></div>
    <p class="hint">Su usuario para entrar después será: <b><?= e($link['uid']) ?></b> · Dirección: innovai.es/comercial/</p></div><?php endif; ?>
  <div class="grid g2"><div class="tw"><table><thead><tr><th>Comercial</th><th>Usuario</th><th>Estado</th><th></th></tr></thead><tbody>
    <?php foreach ($users as $k => $u): ?><tr><td><b><?= e($u['nombre']) ?></b></td><td><?= e($k) ?></td>
      <td><?= !empty($u['desactivado']) ? 'Desactivado' : (!empty($u['hash']) ? 'Activo desde ' . e(dia($u['activado'] ?? '')) : 'Invitación pendiente') ?></td>
      <td><?php if (empty($u['desactivado'])): ?><form method="post" onsubmit="return confirm('¿Quitar el acceso a <?= e($u['nombre']) ?>?')"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="act" value="desactivar"><input type="hidden" name="uid" value="<?= e($k) ?>"><button class="btn s">Quitar acceso</button></form><?php endif; ?></td></tr>
    <?php endforeach; if (!$users): ?><tr><td colspan="4" class="hint" style="padding:18px">Todavía no hay comerciales.</td></tr><?php endif; ?></tbody></table></div>
  <div class="card"><h3>Invitar comercial</h3><form method="post"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="act" value="invitar">
    <label>Nombre</label><input name="nombre" placeholder="Álex" required><label>Usuario (sin espacios)</label><input name="usuario" placeholder="alex" required>
    <div class="btns"><button class="btn">Crear invitación</button></div><p class="hint">Si alguien pierde la contraseña, crea otra invitación con el mismo usuario.</p></form></div></div>

<?php elseif ($v === 'papelera' && $me['admin']):
    $borr = array_filter(cget('eliminados', []), fn($x) => empty($x['purgado'])); uasort($borr, fn($a, $b) => strcmp($b['eliminado'] ?? '', $a['eliminado'] ?? '')); ?>
  <h1>Papelera</h1><p class="sub">Clientes eliminados. Puedes recuperarlos o vaciar la papelera para borrarlos del todo.</p>
  <div class="tw"><table><thead><tr><th>Cliente</th><th>Teléfono</th><th>Eliminado</th><th></th></tr></thead><tbody>
  <?php foreach ($borr as $k => $x): ?><tr><td><b><?= e($x['nombre'] ?? '') ?></b><br><span class="tag"><?= e(($x['empresa'] ?? '') ?: ($x['web'] ?? '—')) ?></span></td><td><?= e($x['telefono'] ?? '') ?></td><td class="hint"><?= e(fecha($x['eliminado'] ?? '')) ?></td>
    <td><form method="post"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="act" value="restaurar"><input type="hidden" name="id" value="<?= e($k) ?>"><button class="btn s">Recuperar</button></form></td></tr>
  <?php endforeach; if (!$borr): ?><tr><td colspan="4" class="hint" style="padding:22px">La papelera está vacía.</td></tr><?php endif; ?></tbody></table></div>
  <?php if ($borr): ?><form method="post" onsubmit="return confirm('Se borrarán definitivamente <?= count($borr) ?> clientes y no se podrán recuperar. ¿Seguro?')" style="margin-top:14px"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="act" value="vaciar"><button class="btn s" style="color:#B91C1C">Vaciar papelera (borrar del todo)</button></form><?php endif; ?>

<?php else: ?><p>No encontrado. <a href="./">Volver</a></p><?php endif; ?>
</main>
<?php endif; ?>
</body></html>
