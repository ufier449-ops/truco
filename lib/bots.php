<?php
/**
 * Bot de relleno para mesas por equipos. Decide una acción a partir del estado completo
 * (solo mira su propia mano y lo que está a la vista en la mesa: no hace trampa con las cartas ajenas).
 */
require_once __DIR__ . '/equipos.php';

function bot_hand_power(array $cards): int { $s = 0; foreach ($cards as $c) $s += t_rank($c); return $s; }

/** Devuelve la acción del bot para el asiento $p, o null si no le toca nada. */
function bot_decide(array $G, int $p): ?array {
    $o = q_options($G, $p);
    $S = $G['S'] ?? null;
    if (!$S) return null;
    if ($o['next']) return ['type' => 'next'];
    $env = t_envido_points($S['orig'][$p]);
    $hand = $S['hands'][$p];
    $power = bot_hand_power($S['orig'][$p]);
    $myTeam = q_team($p);
    $behind = $G['scores'][1 - $myTeam] - $G['scores'][$myTeam];

    if ($o['respond'] === 'envido') {
        $calls = $S['envido']['calls'];
        $isFalta = in_array('F', $calls, true);
        $need = $isFalta ? 30 : (count($calls) >= 2 ? 28 : 25);
        if ($env >= 31 && in_array('R', $o['envido'], true) && !$isFalta && random_int(0, 2) === 0) return ['type' => 'envido', 'k' => 'R'];
        return ['type' => 'envidoResp', 'yes' => $env >= $need || ($env >= $need - 3 && random_int(0, 3) === 0)];
    }
    if ($o['respond'] === 'truco') {
        if ($o['envido'] && $env >= 27) return ['type' => 'envido', 'k' => 'E']; // el envido está primero
        $lvl = $S['truco']['pendingLevel'];
        $won = 0; $lost = 0;
        foreach ($S['results'] as $r) { if ($r === $myTeam) $won++; elseif ($r !== 'p') $lost++; }
        $left = bot_hand_power($hand);
        $score = $left + $won * 12 - $lost * 12 + ($behind > 8 ? 6 : 0);
        $thr = count($S['results']) === 0 ? 24 + $lvl * 2 : 10 + $lvl * 2;
        if ($score >= $thr + 10 && !empty($o['raise']) && random_int(0, 2) === 0) return ['type' => 'truco'];
        return ['type' => 'trucoResp', 'yes' => $score >= $thr || random_int(0, 9) === 0];
    }
    if (!$o['play']) return null;

    // cantar antes de jugar
    if ($o['envido'] && ($env >= 28 || ($env >= 25 && random_int(0, 2) === 0))) return ['type' => 'envido', 'k' => $env >= 31 && random_int(0, 1) ? 'R' : 'E'];
    if ($o['truco']) {
        $bazas = count($S['results']);
        $won = 0; foreach ($S['results'] as $r) if ($r === $myTeam) $won++;
        $best = max(array_map('t_rank', $hand ?: [['n' => 4, 's' => 'oro']]));
        if (($bazas === 0 && $power >= 30 && random_int(0, 2) === 0) || ($won >= 1 && $best >= 10) || ($bazas === 0 && random_int(0, 14) === 0))
            return ['type' => 'truco'];
    }

    // qué carta tirar
    $b = count($S['results']);
    $max = -1; $maxTeam = null;
    foreach (q_order($G, $S['leaders'][$b]) as $s) {
        if (count($S['played'][$s]) <= $b) continue;
        $r = t_rank($S['played'][$s][$b]);
        if ($r > $max) { $max = $r; $maxTeam = q_team($s); } elseif ($r === $max && q_team($s) !== $maxTeam) $maxTeam = 'p';
    }
    $idx = array_keys($hand);
    usort($idx, fn($a, $c) => t_rank($hand[$a]) <=> t_rank($hand[$c]));
    $lowest = $idx[0]; $highest = $idx[count($idx) - 1];
    if ($maxTeam === $myTeam) return ['type' => 'play', 'idx' => $lowest];      // el compañero ya gana la baza
    if ($max < 0) return ['type' => 'play', 'idx' => $b === 0 && count($hand) === 3 ? $idx[1] : $highest]; // abre la baza
    foreach ($idx as $i) if (t_rank($hand[$i]) > $max) return ['type' => 'play', 'idx' => $i]; // la menor que gana
    return ['type' => 'play', 'idx' => $lowest];
}

/** Asientos que le toca mover a un bot ahora (por pendiente de equipo, uno solo responde). */
function bot_actor(array $G, array $isBot): ?int {
    if ($G['over'] || !isset($G['S'])) return null;
    $S = $G['S'];
    if ($S['over']) {
        foreach ($isBot as $s => $b) if ($b && empty($S['ready'][$s])) return $s;
        return null;
    }
    $a = q_actor($G);
    if (isset($a['seat'])) return !empty($isBot[$a['seat']]) ? $a['seat'] : null;
    // canto pendiente para un equipo: responde un bot solo si en ese equipo no hay humanos
    $seats = q_seats_of($G, $a['team']);
    foreach ($seats as $s) if (empty($isBot[$s])) return null;
    return $seats[0];
}
