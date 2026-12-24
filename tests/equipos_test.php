<?php
/** Pruebas del truco por equipos: casos fijos + miles de partidas al azar y de bots. php tests/equipos_test.php */
require __DIR__ . '/../lib/bots.php';

$fail = 0; $ok = 0;
function check($cond, string $msg) { global $fail, $ok; if ($cond) { $ok++; return; } $fail++; echo "FALLA: $msg\n"; }
function c($n, $s) { return ['n' => $n, 's' => $s]; }

/* ---- casos fijos ---- */
// Baza: gana el equipo de la carta más alta; si la más alta la tienen los dos equipos, parda.
function mk(array $hands, int $mano = 0): array {
    $G = q_new_game(count($hands), 30); $G['mano'] = $mano - 1 < 0 ? count($hands) - 1 : $mano - 1;
    q_new_hand($G);
    $G['S']['hands'] = $hands; $G['S']['orig'] = $hands;
    return $G;
}
$G = mk([[c(4,'oro'),c(5,'oro'),c(6,'oro')], [c(3,'copa'),c(4,'copa'),c(5,'copa')], [c(1,'espada'),c(4,'basto'),c(5,'basto')], [c(2,'copa'),c(6,'copa'),c(7,'copa')]]);
foreach ([0,1,2,3] as $s) q_play_card($G, $s, 0);
check($G['S']['results'][0] === 0, 'baza ganada por el compañero (ancho de espada)');
check($G['S']['leaders'][1] === 2, 'empieza la segunda baza el que ganó la primera');
check(q_turn($G) === 2, 'turno del asiento 2');

$G = mk([[c(3,'oro'),c(5,'oro'),c(6,'oro')], [c(3,'copa'),c(4,'copa'),c(5,'copa')], [c(4,'espada'),c(4,'basto'),c(5,'basto')], [c(2,'copa'),c(6,'copa'),c(7,'copa')]]);
foreach ([0,1,2,3] as $s) q_play_card($G, $s, 0);
check($G['S']['results'][0] === 'p', 'parda cuando los dos equipos tienen un tres');

// Tres del mismo equipo empatados no es parda
$G = mk([[c(3,'oro'),c(5,'oro'),c(6,'oro')], [c(2,'copa'),c(4,'copa'),c(5,'copa')], [c(3,'espada'),c(4,'basto'),c(5,'basto')], [c(2,'oro'),c(6,'copa'),c(7,'copa')]]);
foreach ([0,1,2,3] as $s) q_play_card($G, $s, 0);
check($G['S']['results'][0] === 0, 'empate entre compañeros no es parda');

// Envido por equipo: gana el mejor; empate lo gana el más cerca de la mano
$G = mk([[c(7,'oro'),c(6,'oro'),c(4,'copa')], [c(7,'copa'),c(6,'copa'),c(1,'oro')], [c(1,'basto'),c(2,'copa'),c(3,'espada')], [c(5,'espada'),c(4,'basto'),c(12,'oro')]], 1);
// mano = 1: el orden de "decir" es 1,2,3,0; asientos 0 y 1 tienen 33
check(q_turn($G) === 1, 'empieza la mano');
q_call_envido($G, 1, 'E');
check(q_pending($G)['to'] === 0, 'el envido lo contesta el equipo rival');
q_respond_envido($G, 2 % 2 === 0 ? 0 : 2, true); // responde el asiento 0 (equipo 0)
check($G['scores'][1] === 2 && $G['scores'][0] === 0, 'empate de envido lo gana el más cerca de la mano');
check($G['S']['envido']['reveal']['e'] === [33, 33], 'tantos por equipo');

// El compañero puede responder el truco y solo el equipo que quiso puede subir
$G = mk([[c(1,'espada'),c(1,'basto'),c(7,'espada')], [c(4,'copa'),c(5,'copa'),c(6,'copa')], [c(4,'oro'),c(5,'oro'),c(6,'oro')], [c(4,'basto'),c(5,'basto'),c(6,'basto')]]);
q_call_truco($G, 0);
q_respond_truco($G, 3, true);
check($G['S']['truco']['level'] === 2 && $G['S']['truco']['lastAccepter'] === 1, 'quiso el equipo 1 por el asiento 3');
check(!q_can_call_truco($G, 0), 'el equipo que cantó no puede subir');
// Irse al mazo cuenta para el equipo
$G2 = $G; q_mazo($G2, 0);
check($G2['scores'][1] === 2, 'irse al mazo da los puntos del truco al rival');
// No quiero
$G3 = mk([[c(1,'espada'),c(1,'basto'),c(7,'espada')], [c(4,'copa'),c(5,'copa'),c(6,'copa')], [c(4,'oro'),c(5,'oro'),c(6,'oro')], [c(4,'basto'),c(5,'basto'),c(6,'basto')]]);
q_call_truco($G3, 0); q_respond_truco($G3, 1, false);
check($G3['scores'][0] === 1, 'truco no querido vale 1');

// Vista: no se ven manos ajenas ni señas del rival
$G = mk([[c(1,'espada'),c(1,'basto'),c(7,'espada')], [c(4,'copa'),c(5,'copa'),c(6,'copa')], [c(4,'oro'),c(5,'oro'),c(6,'oro')], [c(4,'basto'),c(5,'basto'),c(6,'basto')]]);
q_apply($G, 0, ['type' => 'sign', 'id' => 'ancho-espada']);
$v1 = q_view($G, 1); $v2 = q_view($G, 2);
check(!in_array('sign', array_column($v1['events'], 'type'), true), 'el rival no ve la seña');
check(in_array('sign', array_column($v2['events'], 'type'), true), 'el compañero ve la seña');
check($v1['S']['myHand'] === $G['S']['hands'][1] && !isset($v1['S']['hands']) && $v1['S']['origs'] === null, 'la vista solo muestra la mano propia');
check($v1['S']['turn'] === 3 && $v2['S']['turn'] === 2, 'turno rotado a la vista de cada uno');
check($v1['scores'] === [0, 0] && $v1['S']['pending'] === null, 'vista base');

/* ---- partidas al azar ---- */
function random_action(array $G, int $p): ?array {
    $o = q_options($G, $p); $acts = [];
    if ($o['next']) $acts[] = ['type' => 'next'];
    if ($o['respond'] === 'envido') { $acts[] = ['type' => 'envidoResp', 'yes' => true]; $acts[] = ['type' => 'envidoResp', 'yes' => false]; }
    if ($o['respond'] === 'truco') { $acts[] = ['type' => 'trucoResp', 'yes' => true]; $acts[] = ['type' => 'trucoResp', 'yes' => false]; if (!empty($o['raise'])) $acts[] = ['type' => 'truco']; }
    foreach ($o['envido'] as $k) $acts[] = ['type' => 'envido', 'k' => $k];
    if ($o['truco']) $acts[] = ['type' => 'truco'];
    if ($o['play']) foreach (array_keys($G['S']['hands'][$p]) as $i) { $acts[] = ['type' => 'play', 'idx' => $i]; $acts[] = ['type' => 'play', 'idx' => $i]; }
    if ($o['mazo'] && random_int(0, 30) === 0) $acts[] = ['type' => 'mazo'];
    return $acts ? $acts[array_rand($acts)] : null;
}
function run_game(int $N, bool $bots): array {
    global $fail;
    $G = q_new_game($N, 30); q_new_hand($G);
    $isBot = array_fill(0, $N, true);
    $steps = 0; $hands = 0;
    while (!$G['over'] && $steps < 20000) {
        $steps++;
        if ($G['S']['over']) {
            $before = $G['handNo'];
            foreach (range(0, $N - 1) as $s) q_apply($G, $s, ['type' => 'next']);
            q_maybe_next($G, range(0, $N - 1));
            check($G['handNo'] === $before + 1, 'pasa a la próxima mano');
            $hands++; continue;
        }
        // invariantes
        $S = $G['S']; $tot = 0;
        foreach (range(0, $N - 1) as $s) { $tot += count($S['hands'][$s]) + count($S['played'][$s]); }
        if ($tot !== 3 * $N) { check(false, "cartas perdidas ($tot)"); break; }
        $ids = []; foreach ($S['orig'] as $h) foreach ($h as $cc) $ids[] = $cc['n'] . $cc['s'];
        if (count(array_unique($ids)) !== 3 * $N) { check(false, 'cartas repetidas'); break; }
        if ($bots) { $p = bot_actor($G, $isBot); $a = $p === null ? null : bot_decide($G, $p); }
        else {
            $act = q_actor($G);
            $p = $act['seat'] ?? q_seats_of($G, $act['team'])[random_int(0, $N / 2 - 1)];
            $a = random_action($G, $p);
        }
        if (!$a) { check(false, "nadie puede actuar (N=$N)"); break; }
        try { q_apply($G, $p, $a); }
        catch (TrucoError $e) { check(false, "acción inválida N=$N " . json_encode($a) . ' ' . $e->getMessage()); break; }
        if ($G['scores'][0] > 30 || $G['scores'][1] > 30) { check(false, 'puntaje pasado del objetivo'); break; }
    }
    check($G['over'], "la partida termina (N=$N, bots=" . (int)$bots . ')');
    check(max($G['scores']) === 30 && $G['scores'][$G['winner']] === 30, 'el ganador llegó a 30');
    return [$hands, $steps];
}
$games = (int)($argv[1] ?? 1500); $handsTot = 0; $wins = [0, 0];
foreach ([4, 6] as $N) foreach ([false, true] as $b) for ($i = 0; $i < $games; $i++) { [$h] = run_game($N, $b); $handsTot += $h; }
echo "OK $ok, fallas $fail, manos jugadas $handsTot\n";
exit($fail ? 1 : 0);
