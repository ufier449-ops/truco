<?php
/**
 * Salas por equipos (2v2, 3v3). Se juegan por link: el que crea la sala elige asientos,
 * los amigos se sientan en un equipo y los lugares vacíos los ocupa un bot al empezar.
 * Las funciones usan out()/fail() y los helpers de api.php.
 */
require_once __DIR__ . '/bots.php';

const MESA_STALE = 35;      // un humano sin consultar por este tiempo pasa a jugar como bot
const BOT_DELAY = 1.1;
const MESA_AUTOSTART = 30;   // mesa pública: arranca sola a los 30 s (o antes si se llena); los que falten son bots      // segundos entre la última jugada y la del bot, para que se vea

function mesa_load(string $code, bool $lock): ?array {
    $st = db()->prepare('SELECT * FROM truco_mesas WHERE code = ?' . ($lock && is_mysql() ? ' FOR UPDATE' : ''));
    $st->execute([$code]);
    $r = $st->fetch();
    if (!$r) return null;
    $r['G'] = json_decode($r['state'], true);
    $r['seats'] = json_decode($r['seats'], true);
    return $r;
}
function mesa_save(array $r): void {
    db()->prepare('UPDATE truco_mesas SET state=?, seats=?, version=?, updated=? WHERE code=?')
        ->execute([json_encode($r['G'], JSON_UNESCAPED_UNICODE), json_encode($r['seats'], JSON_UNESCAPED_UNICODE), $r['version'], time(), $r['code']]);
}
function mesa_seat_of(array $r, string $tok): ?int {
    if ($tok === '') return null;
    foreach ($r['seats'] as $i => $s) if ($s && !empty($s['tok']) && hash_equals($s['tok'], $tok)) return $i;
    return null;
}
function mesa_need_seat(array $r, string $tok): int {
    $s = mesa_seat_of($r, $tok);
    if ($s === null) fail('No estás sentado en esta mesa', 403);
    return $s;
}
function mesa_started(array $r): bool { return isset($r['G']['S']); }
/** Quién juega como bot ahora: los bots y los humanos que se desconectaron hace rato. */
function mesa_bots(array $r): array {
    $now = time(); $b = [];
    foreach ($r['seats'] as $i => $s) $b[$i] = !$s || !empty($s['bot']) || (mesa_started($r) && $now - (int)($s['seen'] ?? 0) > MESA_STALE);
    return $b;
}
function mesa_bot_name(int $i): string { return ['Bot Cacho', 'Bot Pocha', 'Bot Tito', 'Bot Nené', 'Bot Ruso', 'Bot Chola'][$i % 6]; }

function mesa_create(string $name, ?string $pid, int $n, int $target, bool $pub = false): array {
    t_need(in_array($n, [4, 6], true), 'Mesa inválida');
    $now = time();
    $seats = array_fill(0, $n, null);
    $tok = bin2hex(random_bytes(16));
    $seats[0] = ['tok' => $tok, 'name' => $name, 'pid' => $pid, 'seen' => $now, 'bot' => false];
    $G = q_new_game($n, in_array($target, [15, 30], true) ? $target : 30);
    if ($pub) { $G['pub'] = true; $G['autoAt'] = $now + MESA_AUTOSTART; }
    for ($try = 0; $try < 8; $try++) {
        $code = new_code();
        try {
            db()->prepare('INSERT INTO truco_mesas (code, n, state, seats, version, updated, created) VALUES (?, ?, ?, ?, 1, ?, ?)')
                ->execute([$code, $n, json_encode($G), json_encode($seats), $now, $now]);
            return ['room' => $code, 'token' => $tok];
        } catch (PDOException $e) { /* código repetido: probar otro */ }
    }
    fail('No se pudo crear la mesa', 500);
}

/** Vista para un asiento (o para alguien que mira el lobby sin estar sentado). */
function mesa_view(array $r, ?int $me): array {
    $N = (int)$r['n']; $bots = mesa_bots($r); $now = time();
    $seatInfo = fn($i) => [
        'name' => $r['seats'][$i]['name'] ?? (mesa_started($r) ? mesa_bot_name($i) : null),
        'bot' => !$r['seats'][$i] || !empty($r['seats'][$i]['bot']),
        'empty' => !$r['seats'][$i],
        'away' => $r['seats'][$i] && empty($r['seats'][$i]['bot']) && $bots[$i],
        'online' => $r['seats'][$i] && empty($r['seats'][$i]['bot']) && $now - (int)$r['seats'][$i]['seen'] < 12,
    ];
    $base = ['mesa' => true, 'room' => $r['code'], 'N' => $N, 'version' => (int)$r['version'], 'started' => mesa_started($r), 'target' => $r['G']['target']];
    if (!mesa_started($r)) {
        // lobby: asientos absolutos con su equipo
        $base['lobby'] = array_map(fn($i) => $seatInfo($i) + ['team' => $i % 2], range(0, $N - 1));
        $base['mySeat'] = $me; $base['pub'] = !empty($r['G']['pub']);
        $base['host'] = $me === 0 && !$base['pub'];
        if ($base['pub']) $base['autoIn'] = max(0, (int)$r['G']['autoAt'] - time());
        return $base;
    }
    $me = $me ?? 0;
    $v = q_view($r['G'], $me) + $base;
    $v['seats'] = array_map(fn($k) => $seatInfo(($k + $me) % $N), range(0, $N - 1)); // relativo: 0 soy yo
    $v['names'] = array_column($v['seats'], 'name');
    return $v;
}

/** Hace avanzar la mesa: bots que deben mover y paso a la próxima mano. Devuelve true si cambió algo. */
function mesa_start(array &$r): void {
    foreach ($r['seats'] as $i => $s) if (!$s) $r['seats'][$i] = ['tok' => null, 'name' => mesa_bot_name($i), 'pid' => null, 'seen' => 0, 'bot' => true];
    q_new_hand($r['G']);
}
function mesa_full(array $r): bool { foreach ($r['seats'] as $s) if (!$s || !empty($s['bot'])) return false; return true; }
function mesa_tick(array &$r): bool {
    if (!mesa_started($r) && !empty($r['G']['pub'])) {
        $humans = 0; foreach ($r['seats'] as $s) if ($s && empty($s['bot']) && time() - (int)$s['seen'] < 15) $humans++;
        if ($humans === 0) return false;
        if (mesa_full($r) || time() >= (int)$r['G']['autoAt']) { mesa_start($r); stat_inc('mesa_started'); return true; }
        return false;
    }
    if (!mesa_started($r) || $r['G']['over']) return false;
    $G = &$r['G']; $bots = mesa_bots($r);
    $humans = array_keys(array_filter($bots, fn($b) => !$b));
    if (q_maybe_next($G, $humans)) return true;
    $s = bot_actor($G, $bots);
    if ($s === null) return false;
    $last = end($G['events']); $lastT = (float)($last['t'] ?? 0);
    $delay = ($last['type'] ?? '') === 'hand' ? BOT_DELAY + 0.9 : BOT_DELAY;
    if (microtime(true) - $lastT < $delay) return false;
    $a = bot_decide($G, $s);
    if (!$a) return false;
    try { q_apply($G, $s, $a); }
    catch (TrucoError $e) { // nunca debería pasar; si pasa, que juegue la carta más baja posible
        error_log('truco bot: ' . $e->getMessage() . ' ' . json_encode($a));
        $o = q_options($G, $s);
        try {
            if ($o['respond'] === 'envido') q_apply($G, $s, ['type' => 'envidoResp', 'yes' => false]);
            elseif ($o['respond'] === 'truco') q_apply($G, $s, ['type' => 'trucoResp', 'yes' => false]);
            elseif ($o['play']) q_apply($G, $s, ['type' => 'play', 'idx' => 0]);
            elseif ($o['next']) q_apply($G, $s, ['type' => 'next']);
            else return false;
        } catch (TrucoError $e2) { return false; }
    }
    return true;
}

function mesa_api(string $a, array $in): void {
    $tok = (string)($in['token'] ?? $_GET['token'] ?? '');
    if ($a === 'mcreate') {
        $p = player_opt((string)($in['ptoken'] ?? ''));
        $res = mesa_create(room_player_name($p, $in['name'] ?? ''), $p['id'] ?? null, (int)($in['n'] ?? 4), (int)($in['target'] ?? 30));
        stat_inc('mesa_created');
        $r = mesa_load($res['room'], false);
        out($res + ['view' => mesa_view($r, 0)]);
    }
    if ($a === 'mfind') {
        $p = player_opt((string)($in['ptoken'] ?? ''));
        $n = (int)($in['n'] ?? 4); if (!in_array($n, [4, 6], true)) fail('Mesa inválida');
        $name = room_player_name($p, $in['name'] ?? '');
        $now = time();
        begin();
        $st = db()->prepare('SELECT code FROM truco_mesas WHERE n = ? AND created > ? AND updated > ? ORDER BY created ASC LIMIT 30');
        $st->execute([$n, $now - 300, $now - 40]);
        foreach ($st->fetchAll() as $row) {
            $r = mesa_load($row['code'], true);
            if (!$r || empty($r['G']['pub']) || mesa_started($r)) continue;
            // si ya estoy sentado en esta mesa (recargué), vuelvo a mi lugar
            if ($p) foreach ($r['seats'] as $i => $s2) if ($s2 && empty($s2['bot']) && ($s2['pid'] ?? null) === $p['id']) {
                $r['seats'][$i]['seen'] = $now; mesa_save($r); commit();
                out(['room' => $r['code'], 'token' => $s2['tok'], 'view' => mesa_view($r, $i)]);
            }
            $humans = []; foreach ($r['seats'] as $i => $s2) if ($s2 && empty($s2['bot']) && $now - (int)$s2['seen'] < 15) $humans[] = $i;
            if (!$humans) continue; // mesa abandonada
            $free = array_keys(array_filter($r['seats'], fn($s2, $i) => !$s2 || !empty($s2['bot']) || $now - (int)$s2['seen'] >= 15, ARRAY_FILTER_USE_BOTH));
            if (!$free) continue;
            $cnt = [0, 0]; foreach ($humans as $i) $cnt[$i % 2]++;
            usort($free, fn($x, $y) => [$cnt[$x % 2], $x] <=> [$cnt[$y % 2], $y]);
            $seat = $free[0]; $tok2 = bin2hex(random_bytes(16));
            $r['seats'][$seat] = ['tok' => $tok2, 'name' => $name, 'pid' => $p['id'] ?? null, 'seen' => $now, 'bot' => false];
            if (mesa_full($r)) mesa_start($r);
            $r['version']++; mesa_save($r); commit();
            stat_inc('mesa_matched');
            out(['room' => $r['code'], 'token' => $tok2, 'view' => mesa_view($r, $seat)]);
        }
        commit();
        $res = mesa_create($name, $p['id'] ?? null, $n, 30, true);
        stat_inc('mesa_created');
        out($res + ['view' => mesa_view(mesa_load($res['room'], false), 0)]);
    }
    $code = clean_code($in['room'] ?? $_GET['room'] ?? '');
    if ($code === '') fail('Falta el código de la mesa');

    if ($a === 'mstate') {
        $r = mesa_load($code, false);
        if (!$r) fail('Esa mesa no existe', 404);
        $me = mesa_seat_of($r, $tok);
        $since = (int)($_GET['since'] ?? 0);
        $needSeen = $me !== null && time() - (int)$r['seats'][$me]['seen'] >= 4;
        $mayTick = (mesa_started($r) && !$r['G']['over']) || (!mesa_started($r) && !empty($r['G']['pub']));
        if ($needSeen || $mayTick) {
            begin();
            $r = mesa_load($code, true);
            $changed = false;
            if ($me !== null) $r['seats'][$me]['seen'] = time();
            if (mesa_tick($r)) { $r['version']++; $changed = true; }
            mesa_save($r); commit();
            if ($changed && $r['G']['over']) stat_inc('mesa_end');
        }
        if ($since === (int)$r['version']) out(['same' => true, 'version' => (int)$r['version']]);
        out(['view' => mesa_view($r, $me)]);
    }

    begin();
    $r = mesa_load($code, true);
    if (!$r) { rollback(); fail('Esa mesa no existe', 404); }
    $me = mesa_seat_of($r, $tok);

    if ($a === 'mjoin') {
        // ya sentado (recarga): devuelve su asiento
        if ($me !== null) { commit(); out(['room' => $code, 'token' => $tok, 'view' => mesa_view($r, $me)]); }
        $p = player_opt((string)($in['ptoken'] ?? ''));
        if ($p) foreach ($r['seats'] as $i => $s)
            if ($s && empty($s['bot']) && ($s['pid'] ?? null) === $p['id']) { commit(); out(['room' => $code, 'token' => $s['tok'], 'view' => mesa_view($r, $i)]); }
        if (mesa_started($r)) { rollback(); fail('La partida ya empezó', 409); }
        $want = isset($in['seat']) ? (int)$in['seat'] : null;
        $free = array_keys(array_filter($r['seats'], fn($s) => !$s || !empty($s['bot'])));
        if (!$free) { rollback(); fail('La mesa está completa', 409); }
        // prioriza el asiento pedido, si no el primer libre del equipo con menos humanos
        if ($want === null || !in_array($want, $free, true)) {
            $cnt = [0, 0]; foreach ($r['seats'] as $i => $s) if ($s && empty($s['bot'])) $cnt[$i % 2]++;
            usort($free, fn($x, $y) => [$cnt[$x % 2], $x] <=> [$cnt[$y % 2], $y]);
            $want = $free[0];
        }
        $newTok = bin2hex(random_bytes(16));
        $r['seats'][$want] = ['tok' => $newTok, 'name' => room_player_name($p, $in['name'] ?? ''), 'pid' => $p['id'] ?? null, 'seen' => time(), 'bot' => false];
        $r['version']++; mesa_save($r); commit();
        stat_inc('mesa_joined');
        out(['room' => $code, 'token' => $newTok, 'view' => mesa_view($r, $want)]);
    }

    if ($me === null) { rollback(); fail('No estás sentado en esta mesa', 403); }
    $r['seats'][$me]['seen'] = time();

    if ($a === 'msit') { // cambiarse a un asiento libre (elegir equipo)
        if (mesa_started($r)) { rollback(); fail('La partida ya empezó', 409); }
        $to = (int)($in['seat'] ?? -1);
        if (!array_key_exists($to, $r['seats']) || ($r['seats'][$to] && empty($r['seats'][$to]['bot']))) { rollback(); fail('Ese lugar está ocupado', 409); }
        if ($me === 0 && empty($r['G']['pub'])) { rollback(); fail('El que arma la mesa queda en su lugar'); }
        $r['seats'][$to] = $r['seats'][$me]; $r['seats'][$me] = null;
        $r['version']++; mesa_save($r); commit();
        out(['view' => mesa_view($r, $to)]);
    }
    if ($a === 'mleave') { // salir del lobby libera el lugar (el anfitrión no puede irse sin cerrar la mesa)
        if (!mesa_started($r) && ($me !== 0 || !empty($r['G']['pub']))) { $r['seats'][$me] = null; $r['version']++; }
        mesa_save($r); commit();
        out(['ok' => true]);
    }
    if ($a === 'mbot') { // el anfitrión pone o saca un bot de un lugar
        if ($me !== 0 || mesa_started($r)) { rollback(); fail('Solo el que armó la mesa, antes de empezar', 403); }
        $s = (int)($in['seat'] ?? -1);
        if (!array_key_exists($s, $r['seats']) || $s === 0) { rollback(); fail('Lugar inválido'); }
        $cur = $r['seats'][$s];
        if ($cur && empty($cur['bot'])) {
            if (empty($in['kick'])) { rollback(); fail('Ese lugar está ocupado', 409); }
            $r['seats'][$s] = null; // sacar a un jugador del lobby
        } else {
            $r['seats'][$s] = $cur ? null : ['tok' => null, 'name' => mesa_bot_name($s), 'pid' => null, 'seen' => 0, 'bot' => true];
        }
        $r['version']++; mesa_save($r); commit();
        out(['view' => mesa_view($r, $me)]);
    }
    if ($a === 'mstart') {
        if ($me !== 0 || mesa_started($r)) { rollback(); fail('Solo el que armó la mesa puede empezar', 403); }
        mesa_start($r);
        $r['version']++; mesa_save($r); commit();
        stat_inc('mesa_started');
        out(['view' => mesa_view($r, $me)]);
    }
    if ($a === 'mact') {
        if (!mesa_started($r)) { rollback(); fail('La partida todavía no empezó'); }
        $wasOver = $r['G']['over'];
        try { q_apply($r['G'], $me, (array)($in['action'] ?? [])); }
        catch (TrucoError $e) { rollback(); out(['error' => $e->getMessage(), 'view' => mesa_view($r, $me)], 409); }
        mesa_tick($r); // si ahora le toca a un bot y ya pasó el tiempo, que juegue
        $r['version']++; mesa_save($r); commit();
        if (!$wasOver && $r['G']['over']) stat_inc('mesa_end');
        out(['view' => mesa_view($r, $me)]);
    }
    rollback();
    fail('Acción desconocida', 404);
}
