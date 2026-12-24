<?php
/**
 * Motor del truco por equipos (2v2 y 3v3, sin flor). Estado autoritativo del servidor.
 * Reutiliza las reglas puras de lib/truco.php (ranking de cartas, envido, parda).
 *
 * Asientos 0..N-1 alrededor de la mesa; el equipo de cada asiento es asiento % 2,
 * así los compañeros quedan intercalados con los rivales. Puntajes, bazas y cantos son por equipo.
 */
require_once __DIR__ . '/truco.php';

function q_team(int $seat): int { return $seat % 2; }
function q_seats_of(array $G, int $team): array { return array_values(array_filter(range(0, $G['N'] - 1), fn($s) => $s % 2 === $team)); }
/** Asientos en orden de juego empezando por $from. */
function q_order(array $G, int $from): array { $o = []; for ($i = 0; $i < $G['N']; $i++) $o[] = ($from + $i) % $G['N']; return $o; }

function q_new_game(int $n, int $target): array {
    return ['N' => $n, 'target' => $target, 'scores' => [0, 0], 'mano' => random_int(0, $n - 1),
            'over' => false, 'winner' => null, 'handNo' => 0, 'events' => [], 'seq' => 0];
}
function q_new_hand(array &$G): void {
    $N = $G['N'];
    $G['mano'] = ($G['mano'] + 1) % $N;
    $G['handNo']++;
    $d = t_deck();
    $hands = array_fill(0, $N, []);
    for ($i = 0; $i < 3; $i++) foreach (q_order($G, $G['mano']) as $k => $s) $hands[$s][] = $d[$i * $N + $k];
    $G['S'] = [
        'hands' => $hands, 'orig' => $hands, 'played' => array_fill(0, $N, []), 'results' => [], 'leaders' => [$G['mano']],
        'bazaWin' => [],
        'envido' => ['calls' => [], 'lastCaller' => null, 'done' => false, 'reveal' => null],
        'truco' => ['level' => 1, 'pendingLevel' => null, 'caller' => null, 'lastAccepter' => null],
        'stack' => [], 'over' => false, 'summary' => null, 'ready' => array_fill(0, $N, false), 'overAt' => null,
    ];
    q_event($G, null, 'hand', ['handNo' => $G['handNo'], 'mano' => $G['mano']]);
}
function q_event(array &$G, $p, string $type, array $data = []): void {
    $G['seq']++;
    $G['events'][] = ['seq' => $G['seq'], 'p' => $p, 'type' => $type, 't' => microtime(true)] + $data;
    if (count($G['events']) > 60) $G['events'] = array_slice($G['events'], -60);
}
function q_pending(array $G) { $st = $G['S']['stack'] ?? []; return $st ? $st[count($st) - 1] : null; }
function q_live(array $G): bool { return isset($G['S']) && !$G['S']['over'] && !$G['over']; }
/** Asiento al que le toca jugar carta (aunque haya un canto pendiente, que responde un equipo). */
function q_turn(array $G): int {
    $S = $G['S']; $b = count($S['results']);
    foreach (q_order($G, $S['leaders'][$b]) as $s) if (count($S['played'][$s]) <= $b) return $s;
    return $S['leaders'][$b];
}
/** Quién tiene que actuar: ['team' => t] si hay un canto pendiente, si no ['seat' => s]. */
function q_actor(array $G): array {
    $top = q_pending($G);
    return $top ? ['team' => $top['to']] : ['seat' => q_turn($G)];
}
function q_can_envido(array $G, int $p): bool {
    if (!q_live($G)) return false;
    $S = $G['S'];
    if (count($S['results']) > 0 || count($S['played'][$p]) > 0 || $S['envido']['done'] || $S['envido']['calls']) return false;
    $top = q_pending($G);
    if (!$top) return q_turn($G) === $p && $S['truco']['level'] === 1 && $S['truco']['lastAccepter'] === null;
    return $top['type'] === 'truco' && $top['to'] === q_team($p) && $S['truco']['pendingLevel'] === 2;
}
function q_can_call_truco(array $G, int $p): bool {
    if (!q_live($G) || q_pending($G) || q_turn($G) !== $p) return false;
    $t = $G['S']['truco']; if ($t['level'] >= 4) return false;
    return $t['lastAccepter'] === null ? $t['level'] === 1 : $t['lastAccepter'] === q_team($p);
}
function q_add_points(array &$G, int $team, int $n): void {
    $G['scores'][$team] = min($G['target'], $G['scores'][$team] + $n);
    if ($G['scores'][$team] >= $G['target'] && !$G['over']) {
        $G['over'] = true; $G['winner'] = $team; $G['S']['over'] = true;
        q_event($G, null, 'gameover', ['winner' => $team]);
    }
}
function q_end_hand(array &$G, int $team, int $pts, string $why): void {
    if ($G['over']) return;
    $G['S']['stack'] = []; $G['S']['over'] = true; $G['S']['overAt'] = time();
    q_add_points($G, $team, $pts);
    $G['S']['summary'] = ['w' => $team, 'pts' => $pts, 'why' => $why];
    q_event($G, null, 'handover', ['w' => $team, 'pts' => $pts]);
}

/* ---------- acciones ---------- */
function q_call_envido(array &$G, int $p, string $k): void {
    t_need(q_live($G) && isset(ENV_NAMES[$k]));
    $S = &$G['S']; $top = q_pending($G);
    if ($top && $top['type'] === 'envido') {
        t_need($top['to'] === q_team($p) && in_array($k, t_env_next($S['envido']['calls']), true));
        $S['stack'][count($S['stack']) - 1]['to'] = 1 - q_team($p);
    } else {
        t_need(q_can_envido($G, $p));
        $S['stack'][] = ['type' => 'envido', 'to' => 1 - q_team($p)];
    }
    $S['envido']['calls'][] = $k; $S['envido']['lastCaller'] = $p;
    q_event($G, $p, 'say', ['text' => '¡' . ENV_NAMES[$k] . '!']);
}
function q_respond_envido(array &$G, int $p, bool $yes): void {
    t_need(q_live($G));
    $top = q_pending($G); t_need($top && $top['type'] === 'envido' && $top['to'] === q_team($p));
    $S = &$G['S'];
    array_pop($S['stack']); $S['envido']['done'] = true;
    $calls = $S['envido']['calls']; $callerTeam = q_team($S['envido']['lastCaller']);
    if (!$yes) {
        $pts = t_env_rejected($calls);
        q_event($G, $p, 'say', ['text' => 'No quiero']);
        $S['envido']['reveal'] = ['rejected' => true, 'w' => $callerTeam, 'pts' => $pts];
        q_add_points($G, $callerTeam, $pts);
        return;
    }
    // cada uno "dice" sus tantos en orden desde la mano; gana el mejor y, si empatan, el más cerca de la mano
    $best = -1; $bestSeat = null; $byTeam = [0, 0];
    foreach (q_order($G, $G['mano']) as $s) {
        $e = t_envido_points($S['orig'][$s]);
        $byTeam[q_team($s)] = max($byTeam[q_team($s)], $e);
        if ($e > $best) { $best = $e; $bestSeat = $s; }
    }
    $w = q_team($bestSeat);
    $pts = t_env_accepted($calls, $G['target'], $G['scores']);
    $S['envido']['reveal'] = ['e' => $byTeam, 'w' => $w, 'seat' => $bestSeat, 'pts' => $pts];
    q_event($G, $p, 'say', ['text' => '¡Quiero!']);
    q_event($G, $bestSeat, 'envido', ['e' => $byTeam, 'w' => $w, 'pts' => $pts, 'best' => $best]);
    q_add_points($G, $w, $pts);
}
function q_call_truco(array &$G, int $p): void {
    t_need(q_live($G));
    $S = &$G['S']; $top = q_pending($G); $t = &$S['truco'];
    if ($top && $top['type'] === 'truco') {
        t_need($top['to'] === q_team($p) && $t['pendingLevel'] < 4);
        $t['level'] = $t['pendingLevel']; $t['lastAccepter'] = q_team($p);
        $t['pendingLevel'] = $t['level'] + 1; $t['caller'] = $p;
        $S['stack'][count($S['stack']) - 1]['to'] = 1 - q_team($p);
        q_event($G, $p, 'say', ['text' => '¡Quiero ' . mb_strtolower(TRUCO_NAMES[$t['pendingLevel']]) . '!', 'shake' => true]);
    } else {
        t_need(q_can_call_truco($G, $p));
        $t['pendingLevel'] = $t['level'] + 1; $t['caller'] = $p;
        $S['stack'][] = ['type' => 'truco', 'to' => 1 - q_team($p)];
        q_event($G, $p, 'say', ['text' => '¡' . TRUCO_NAMES[$t['pendingLevel']] . '!', 'shake' => true]);
    }
}
function q_respond_truco(array &$G, int $p, bool $yes): void {
    t_need(q_live($G));
    $top = q_pending($G); t_need($top && $top['type'] === 'truco' && $top['to'] === q_team($p));
    $S = &$G['S']; array_pop($S['stack']); $t = &$S['truco'];
    if ($yes) {
        $t['level'] = $t['pendingLevel']; $t['lastAccepter'] = q_team($p); $t['pendingLevel'] = null;
        q_event($G, $p, 'say', ['text' => '¡Quiero!']);
    } else {
        $pts = $t['level']; $declined = $t['pendingLevel']; $t['pendingLevel'] = null;
        q_event($G, $p, 'say', ['text' => 'No quiero']);
        q_end_hand($G, q_team($t['caller']), $pts, 'nq:' . $declined);
    }
}
function q_mazo(array &$G, int $p): void {
    t_need(q_live($G));
    $top = q_pending($G);
    if ($top) { t_need($top['type'] === 'truco' && $top['to'] === q_team($p)); q_respond_truco($G, $p, false); return; }
    t_need(q_turn($G) === $p);
    q_event($G, $p, 'say', ['text' => 'Nos vamos al mazo']);
    q_end_hand($G, 1 - q_team($p), $G['S']['truco']['level'], 'mazo:' . $p);
}
function q_play_card(array &$G, int $p, int $idx): void {
    t_need(q_live($G) && !q_pending($G) && q_turn($G) === $p && isset($G['S']['hands'][$p][$idx]));
    $S = &$G['S'];
    $c = array_splice($S['hands'][$p], $idx, 1)[0];
    $S['played'][$p][] = $c;
    $b = count($S['results']);
    q_event($G, $p, 'play', ['b' => $b, 'card' => $c]);
    foreach ($S['played'] as $pl) if (count($pl) <= $b) return; // falta que jueguen otros
    // baza completa: la gana el equipo de la carta más alta; si la más alta está en los dos equipos, parda
    $max = -1; $teams = []; $winSeat = null;
    foreach (q_order($G, $S['leaders'][$b]) as $s) {
        $r = t_rank($S['played'][$s][$b]);
        if ($r > $max) { $max = $r; $teams = [q_team($s) => true]; $winSeat = $s; }
        elseif ($r === $max) $teams[q_team($s)] = true;
    }
    $res = count($teams) > 1 ? 'p' : q_team($winSeat);
    $S['results'][] = $res;
    $S['bazaWin'][] = $res === 'p' ? null : $winSeat;
    $S['leaders'][] = $res === 'p' ? $S['leaders'][$b] : $winSeat; // el que ganó la baza empieza la próxima
    $w = t_hand_winner($S['results'], q_team($G['mano']));
    if ($w !== null) q_end_hand($G, $w, $S['truco']['level'], 'bazas');
}
function q_maybe_next(array &$G, array $humans, int $autoSeconds = 10): bool {
    if ($G['over'] || !isset($G['S']) || !$G['S']['over']) return false;
    $S = $G['S'];
    $allReady = true;
    foreach ($humans as $s) if (empty($S['ready'][$s])) $allReady = false;
    if ($allReady || ($S['overAt'] && time() - $S['overAt'] >= $autoSeconds)) { q_new_hand($G); return true; }
    return false;
}
function q_apply(array &$G, int $p, array $a): void {
    switch ($a['type'] ?? '') {
        case 'play': q_play_card($G, $p, (int)($a['idx'] ?? -1)); break;
        case 'envido': q_call_envido($G, $p, (string)($a['k'] ?? '')); break;
        case 'envidoResp': q_respond_envido($G, $p, !empty($a['yes'])); break;
        case 'truco': q_call_truco($G, $p); break;
        case 'trucoResp': q_respond_truco($G, $p, !empty($a['yes'])); break;
        case 'mazo': q_mazo($G, $p); break;
        case 'next':
            t_need(isset($G['S']) && $G['S']['over'] && !$G['over']);
            $G['S']['ready'][$p] = true; break;
        case 'sign':
            // seña al compañero: solo la ve su equipo (se filtra en la vista)
            $id = preg_replace('/[^a-z0-9-]/', '', (string)($a['id'] ?? ''));
            t_need(q_live($G) && in_array($id, ['ancho-espada', 'ancho-basto', 'siete-espada', 'siete-oro', 'tres', 'envido', 'nada'], true), 'Seña inválida');
            q_event($G, $p, 'sign', ['id' => $id, 'team' => q_team($p)]); break;
        default: throw new TrucoError('Acción desconocida');
    }
}
/** Acciones válidas para un asiento ahora mismo (el cliente arma los botones con esto). */
function q_options(array $G, int $p): array {
    $o = ['play' => false, 'envido' => [], 'truco' => false, 'respond' => null, 'mazo' => false, 'next' => false];
    if (isset($G['S']) && $G['S']['over'] && !$G['over']) { $o['next'] = empty($G['S']['ready'][$p]); return $o; }
    if (!q_live($G)) return $o;
    $top = q_pending($G); $S = $G['S'];
    if ($top) {
        if ($top['to'] !== q_team($p)) return $o;
        if ($top['type'] === 'envido') {
            $o['respond'] = 'envido';
            $o['envido'] = t_env_next($S['envido']['calls']);
        } else {
            $o['respond'] = 'truco';
            $o['raise'] = $S['truco']['pendingLevel'] < 4 ? $S['truco']['pendingLevel'] + 1 : null;
            if (q_can_envido($G, $p)) $o['envido'] = t_env_next([]);
            $o['mazo'] = true;
        }
        return $o;
    }
    if (q_turn($G) !== $p) return $o;
    $o['play'] = true; $o['mazo'] = true;
    if (q_can_envido($G, $p)) $o['envido'] = t_env_next([]);
    if (q_can_call_truco($G, $p)) $o['truco'] = $S['truco']['level'] + 1;
    return $o;
}

/** Vista de un asiento: rota la mesa para que quien mira sea el 0 y su equipo el 0. Oculta manos ajenas. */
function q_view(array $G, int $me): array {
    $N = $G['N'];
    $rs = fn($s) => $s === null ? null : (($s - $me + $N) % $N);           // asiento absoluto -> relativo
    $rt = fn($t) => ($t === null || $t === 'p') ? $t : (($t - q_team($me) + 2) % 2); // equipo absoluto -> relativo
    $rot = fn(array $a) => array_map(fn($i) => $a[($i + $me) % $N], range(0, $N - 1));
    $pairT = fn(array $a) => q_team($me) === 0 ? $a : [$a[1], $a[0]];
    $v = ['N' => $N, 'target' => $G['target'], 'scores' => $pairT($G['scores']), 'mano' => $rs($G['mano']),
          'over' => $G['over'], 'winner' => $rt($G['winner']), 'handNo' => $G['handNo'], 'seq' => $G['seq']];
    $v['events'] = [];
    foreach ($G['events'] as $e) {
        if ($e['type'] === 'sign' && $e['team'] !== q_team($me)) continue; // las señas del rival no se ven
        $e['p'] = $rs($e['p']);
        foreach (['w', 'winner', 'team'] as $k) if (array_key_exists($k, $e)) $e[$k] = $rt($e[$k]);
        if (isset($e['mano'])) $e['mano'] = $rs($e['mano']);
        if (isset($e['e'])) $e['e'] = $pairT($e['e']);
        unset($e['t']);
        $v['events'][] = $e;
    }
    if (!isset($G['S'])) return $v;
    $S = $G['S'];
    $show = $S['over'] || $G['over'];
    $rv = $S['envido']['reveal'];
    if ($rv) { $rv['w'] = $rt($rv['w']); if (isset($rv['e'])) $rv['e'] = $pairT($rv['e']); if (isset($rv['seat'])) $rv['seat'] = $rs($rv['seat']); }
    $top = q_pending($G);
    $v['S'] = [
        'myHand' => $S['hands'][$me],
        'counts' => array_map('count', $rot($S['hands'])),
        'myOrig' => $S['orig'][$me],
        'origs' => $show ? $rot($S['orig']) : null,
        'played' => $rot($S['played']),
        'results' => array_map($rt, $S['results']),
        'bazaWin' => array_map($rs, $S['bazaWin']),
        'leaders' => array_map($rs, $S['leaders']),
        'envido' => ['calls' => $S['envido']['calls'], 'lastCaller' => $rs($S['envido']['lastCaller']), 'done' => $S['envido']['done'], 'reveal' => $rv],
        'truco' => ['level' => $S['truco']['level'], 'pendingLevel' => $S['truco']['pendingLevel'], 'caller' => $rs($S['truco']['caller'])],
        'pending' => $top ? ['type' => $top['type'], 'to' => $rt($top['to'])] : null,
        'turn' => q_live($G) ? $rs(q_turn($G)) : null,
        'over' => $S['over'],
        'summary' => $S['summary'] ? ['w' => $rt($S['summary']['w']), 'pts' => $S['summary']['pts'], 'why' => q_why($S['summary']['why'], $rs)] : null,
        'ready' => $rot($S['ready']),
    ];
    $v['opts'] = q_options($G, $me);
    return $v;
}
function q_why(string $why, callable $rs): array {
    if (str_starts_with($why, 'nq:')) return ['k' => 'nq', 'lvl' => (int)substr($why, 3)];
    if (str_starts_with($why, 'mazo:')) return ['k' => 'mazo', 'p' => $rs((int)substr($why, 5))];
    return ['k' => $why];
}
