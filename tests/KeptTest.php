<?php
declare(strict_types=1);
// php tests/KeptTest.php — what a site names is kept at STORE: told before it is written here, personal values only sealed, erased
// there when it ends here, never when it is merely missing, and put back as it was.
namespace gCore\Contracts\Events {
    /** The test's own clock: forty-six days later is a line, not a wait. */
    function time(): int { return $GLOBALS['NOW']; }
}

namespace {
require __DIR__ . '/../src/Events/Sealer.php';
require __DIR__ . '/../src/Events/Kept.php';
use gCore\Contracts\Events\Kept;
use gCore\Contracts\Events\Sealer;

$NOW = \time();
$pass = 0; $fail = 0;
function ok(string $w, bool $c, $got = null): void { global $pass, $fail; $c ? $pass++ : $fail++; printf("  %-4s %s%s\n", $c ? 'ok' : 'FAIL', $w, $c ? '' : '   got: ' . json_encode($got)); }
ini_set('error_log', '/dev/null');

/** Strings, hashes and streams with the answers phpredis gives; keys end by the test's clock. */
final class Kv {
    public array $d = []; public array $x = []; public array $end = []; public array $locks = []; public array $log = []; public bool $down = false; public int $n = 0; public array $groups = [];
    private function live(string $k): bool { if (isset($this->end[$k]) && $this->end[$k] <= $GLOBALS['NOW']) { unset($this->d[$k], $this->end[$k]); } return isset($this->d[$k]); }
    public function get(string $k) { return $this->live($k) && is_string($this->d[$k]) ? $this->d[$k] : false; }
    public function set(string $k, $v, ?int $t = null): bool { $this->log[] = "set $k"; $this->d[$k] = (string)$v; unset($this->end[$k]); if ($t) { $this->end[$k] = $GLOBALS['NOW'] + $t; } return true; }
    public function setex(string $k, int $t, $v): bool { return $this->set($k, $v, $t); }
    public function exists(string $k): bool { return $this->live($k); }
    public function delete(string $k): bool { $h = $this->live($k); unset($this->d[$k], $this->end[$k]); return $h; }
    public function hGet(string $k, string $f) { return $this->live($k) ? ($this->d[$k][$f] ?? false) : false; }
    public function hSet(string $k, string $f, $v): bool { $this->log[] = "hset $k $f"; $this->live($k); $this->d[$k][$f] = (string)$v; return true; }
    public function hDel(string $k, string $f): bool { if (!$this->live($k)) { return false; } unset($this->d[$k][$f]); if ($this->d[$k] === []) { unset($this->d[$k]); } return true; }
    public function hGetAll(string $k): array { return $this->live($k) && is_array($this->d[$k]) ? $this->d[$k] : []; }
    public function expire(string $k, int $t): bool { if (!$this->live($k)) { return false; } $this->end[$k] = $GLOBALS['NOW'] + $t; return true; }
    public function ttl(string $k): int { return isset($this->end[$k]) ? $this->end[$k] - $GLOBALS['NOW'] : -1; }
    public function incr(string $k) { return $this->d[$k] = (string)((int)($this->d[$k] ?? 0) + 1); }
    public function fcall(string $f, array $k, array $a) { if ($f === 'GNODE_LOCK_ACQUIRE') { if (isset($this->locks[$k[0]])) { return 0; } $this->locks[$k[0]] = $a[1]; return 1; } unset($this->locks[$k[0]]); return 1; }
    public function xAdd(string $k, string $id, array $f): string { if ($this->down) { throw new \RuntimeException('down'); } $id = $id === '*' ? $GLOBALS['NOW'] * 1000 . '-' . ++$this->n : $id; $this->log[] = "xadd $k"; $this->x[$k][$id] = array_map('strval', $f); return $id; }
    public function xRange(string $k, string $a = '-', string $b = '+', ?int $c = null): array {
        $n = static fn (string $s): array => array_map('intval', explode('-', ltrim($s, '(') . '-0')); $out = [];
        foreach ($this->x[$k] ?? [] as $id => $f) { $i = $n($id); if (($a === '-' || ($a[0] === '(' ? $i > $n($a) : $i >= $n($a))) && ($b === '+' || $i <= $n($b))) { $out[$id] = $f; } if ($c !== null && count($out) === $c) { break; } }
        return $out;
    }
    public function xRevRange(string $k, string $b = '+', string $a = '-', ?int $c = null): array { return array_slice(array_reverse($this->x[$k] ?? [], true), 0, $c, true); }
    public function xDel(string $k, array $ids): int { foreach ($ids as $i) { unset($this->x[$k][$i]); } return count($ids); }
    public function xInfo(string $s, string $k, ?string $g = null): array { return $this->groups; }
}
final class Seal extends Sealer {
    public int $n = 0; public bool $broken = false;
    public function __construct() {}
    public function seal(string $plain, string $context): string { if ($this->broken) { throw new \RuntimeException('no tool'); } $this->n++; return 'gs1:' . base64_encode($context . "\0" . $plain); }
    public static function open(array $e): array { if (isset($e['sc'])) { [$ctx, $e['p']] = explode("\0", base64_decode(substr($e['sc'], 4)), 2); if ($ctx !== "gs1|{s}:app:events|{$e['t']}|{$e['id']}|{$e['v']}") { $e['p'] = '{}'; } } return $e; }
}
/** STORE: reads the stream, keeps every row, erases by subject. */
final class Store {
    public array $rows = []; public array $asked = []; private string $at = '0-0'; public bool $silent = false;
    public function read(Kv $kv): void { foreach ($kv->xRange('{s}:app:events', '(' . $this->at) as $id => $f) { $this->rows[$id] = $f; $this->at = $id; } $kv->groups = [['last-delivered-id' => $this->at, 'pending' => 0]]; }
    public function eraser(): callable { return function (string $sj): bool { if ($this->silent) { throw new \RuntimeException('no answer'); } $this->asked[] = $sj; $this->rows = array_filter($this->rows, static fn (array $f): bool => ($f['sj'] ?? '') !== $sj); return true; }; }
    public function events(): array { $out = []; foreach ($this->rows as $id => $f) { $out[] = ['at' => $id] + Seal::open($f); } return $out; }
}
$keep = ['parts' => ['r' => ['a', 'b'], 'd' => 46, 'p' => 'people:mail'],
    'keys' => [
        'shop:settings' => ['as' => 'shop.settings'],
        'shop:guests' => ['as' => 'shop.guests', 'sealed' => true],
        'shop:{r}:{d}:orders' => ['as' => 'shop.orders', 'sealed' => true, 'one' => 'shop:{r}:{d}', 'days' => 45],
        'shop:{r}:{d}:day' => ['as' => 'shop.day', 'sealed' => true, 'one' => 'shop:{r}:{d}'],
        'people:mail' => ['as' => 'people.mail'],
        'people:one:{p}' => ['as' => 'people.one', 'sealed' => true],
        'shop:log' => ['as' => 'shop.log', 'stream' => true]],
    'not' => ['shop:cache:*' => 'asked again']];
$make = static function (?Kv $kv = null, ?Seal $seal = null) use ($keep): array { $kv ??= new Kv(); $seal ??= new Seal(); return [$kv, new Kept($kv, 's', $keep, $seal, static fn (): string => 'acct:1'), $seal, new Store()]; };
$day = static fn (int $ago): string => (new \DateTimeImmutable("-{$ago} days", new \DateTimeZone('Europe/Amsterdam')))->format('Y-m-d');
$state = static function (Kv $kv): array { $out = []; foreach (array_keys($kv->d) as $k) { if (!str_contains($k, ':app:')) { $v = is_array($kv->d[$k]) ? array_filter($kv->d[$k], static fn ($x) => $x !== '') : $kv->d[$k]; if ($v !== []) { is_array($v) && ksort($v); $out[$k] = $v; } } } foreach ($kv->x as $k => $r) { if (!str_contains($k, ':app:')) { $out[$k] = $r; } } ksort($out); return $out; };

echo "a write\n";
[$kv, $k, $seal, $st] = $make();
$k->set('{s}:shop:settings', '{"open":"é"}'); $ev = array_values($kv->x['{s}:app:events'])[0];
ok('is an event first, then the value', array_values(array_filter($kv->log, static fn ($l) => !str_contains($l, 'app:kept'))) === ['xadd {s}:app:events', 'set {s}:shop:settings'], $kv->log);
ok('marked for STORE, with who, under its own kind', [$ev['pz'], $ev['t'], $ev['id'], $ev['op'], $ev['by'], $ev['p'], $ev['sj'] ?? ''] === ['1', 'app.shop.settings', 'shop:settings', 'set', 'acct:1', '{"value":"{\"open\":\"é\"}"}', ''], $ev);
$k->set('{s}:shop:settings', '{"open":"é"}'); ok('the same again is no event', count($kv->x['{s}:app:events']) === 1);
$k->set('{s}:shop:cache:x', '1'); $k->set('{t}:shop:settings', '1'); ok('what is not named, or another site\'s, passes by', count($kv->x['{s}:app:events']) === 1 && $kv->get('{s}:shop:cache:x') === '1' && $kv->get('{t}:shop:settings') === '1');
$k->hSet('{s}:shop:guests', 'g1', 'Anna likes wine'); $ev = array_values($kv->x['{s}:app:events'])[1];
ok('a personal value leaves only sealed, with a subject that says nothing', !str_contains(json_encode($kv->x), 'Anna') && $ev['sx'] === 'value' && $ev['p'] === '{}' && preg_match('/\As\.k\.[0-9a-f]{32}\z/', $ev['sj']) === 1 && Seal::open($ev)['p'] === '{"value":"Anna likes wine"}', $ev);
$k->delete('{s}:shop:guests'); ok('a hash taken away: each of its entries is gone', array_values($kv->x['{s}:app:events'])[2]['op'] === 'gone' && !$kv->exists('{s}:shop:guests'));
$k->xAdd('{s}:shop:log', '*', ['what' => 'x', 'n' => '1']); $k->xAdd('{s}:shop:log', '*', ['what' => 'y', 'n' => '2']); ok('a stream: each entry once, under its own place', array_column(array_slice(array_values($kv->x['{s}:app:events']), 3), 'id') === array_map(static fn ($i) => 'shop:log|' . $i, array_keys($kv->x['{s}:shop:log'])));

echo "STORE never stands in the way\n";
[$kv, $k, $seal, $st] = $make(); $kv->down = true;
$k->set('{s}:shop:settings', 'A'); ok('no stream: the value is here, the event is owed', $kv->get('{s}:shop:settings') === 'A' && $k->owing() && $kv->hGetAll('{s}:app:owed') === ['shop:settings' => '1']);
$kv->down = false; $k->set('{s}:shop:settings', 'B'); $n = $k->settle(); ok('later it is told, as it is by then, once', [$n['owed'], count($kv->x['{s}:app:events']), Seal::open(array_values($kv->x['{s}:app:events'])[0])['p']] === [0, 1, '{"value":"B"}'], $n);
$seal->broken = true; $k->hSet('{s}:shop:guests', 'g1', 'Anna'); ok('a seal that fails: never in clear instead', !str_contains(json_encode($kv->x), 'Anna') && $kv->hGet('{s}:shop:guests', 'g1') === 'Anna' && $k->owing());
$seal->broken = false; $k->settle(); ok('and sealed when it can', count($kv->x['{s}:app:events']) === 2 && !str_contains(json_encode($kv->x), 'Anna'));
[$kv2, , , ] = $make(); $bare = new Kept($kv2, 's', $keep, null); $bare->hSet('{s}:shop:guests', 'g1', 'Anna'); ok('no key of STORE here: owed, not in clear', ($kv2->x['{s}:app:events'] ?? []) === [] && $bare->owing());
[$kv, $k, $seal, $st] = $make(); for ($i = 0; $i < 60; $i++) { $k->hSet('{s}:shop:guests', "g$i", "n$i"); } ok('many at once: some now, the rest after the answer', $seal->n === 40 && count($kv->hGetAll("{s}:app:owed")) === 20 && $k->settle()["told"] === 20 && $seal->n === 60, $seal->n);
$kv->locks['{s}:app:lock:' . substr(hash('sha256', 'shop:settings'), 0, 20)] = 'other'; $k->set('{s}:shop:settings', 'Z'); ok('someone else is telling about the same entry: written, and owed', $kv->get('{s}:shop:settings') === 'Z' && isset($kv->hGetAll('{s}:app:owed')['shop:settings'])); $kv->locks = []; $k->settle();

echo "what was here before\n";
[$kv, $k, $seal, $st] = $make(); $kv->set('{s}:shop:settings', 'old'); $kv->hSet('{s}:shop:a:' . $day(3) . ':orders', '12', 'soup'); $kv->hSet('{s}:people:mail', 'h', 'p1'); $kv->set('{s}:people:one:p1', 'Anna'); $kv->set('{s}:people:one:p2', 'nobody points at me'); $kv->xAdd('{s}:shop:log', '*', ['what' => 'was']);
$n = $k->settle(null, 20, true); ok('the first night tells all of it, found by its parts', array_column($kv->x['{s}:app:events'], 'id') == ['shop:settings', 'shop:a:' . $day(3) . ':orders|12', 'people:mail|h', 'people:one:p1', 'shop:log|' . array_key_first($kv->x['{s}:shop:log'])], array_column($kv->x['{s}:app:events'], 'id'));
$n = $k->settle(null, 20, true); ok('the second night nothing', [$n['told'], $n['lost'], $n['kept']] === [0, 0, 4], $n);
$kv->set('{s}:shop:settings', 'behind its back'); $n = $k->settle(null, 20, true); ok('what another program changed is found', $n['told'] === 1);
$NOW += 301 * 86400; $n = $k->settle(null, 20, true); ok('what never changes is told again before STORE\'s own term ends', $n['told'] >= 3, $n); $NOW -= 301 * 86400;

echo "what ends here ends there\n";
[$kv, $k, $seal, $st] = $make(); $o = '{s}:shop:a:' . $day(0) . ':orders'; $k->hSet($o, '1', 'Anna'); $k->expire($o, 45 * 86400); $k->setex('{s}:shop:a:' . $day(0) . ':day', 45 * 86400, 'busy'); $k->hSet('{s}:shop:guests', 'g1', 'Anna'); $st->read($kv);
$n = $k->settle($st->eraser(), 20, true); ok('nothing is over yet', $st->asked === [] && count($st->rows) === 3);
$NOW += 47 * 86400; $n = $k->settle($st->eraser(), 20, true); ok('after its time: one day is one question, and only that day', count($st->asked) === 1 && array_column(array_values($st->rows), 'id') === ['shop:guests|g1'] && $n['lost'] === 0, [$st->asked, $n]);
$NOW += 700; $k->settle($st->eraser(), 20, true); ok('and never again', count($st->asked) === 1 && $kv->hGetAll('{s}:app:erase') === []);
$k->hDel('{s}:shop:guests', 'g1'); $st->read($kv); $k->settle($st->eraser(), 20, true); ok('taken away: a week to change one\'s mind', count($st->asked) === 1);
$NOW += 8 * 86400; $k->settle($st->eraser(), 20, true); ok('then it goes there too', count($st->asked) === 2 && array_filter($st->rows, static fn ($r) => isset($r['sc'])) === []);
[$kv, $k, $seal, $st] = $make(); for ($i = 0; $i < 5; $i++) { $k->hSet('{s}:shop:guests', "g$i", "n$i"); } $st->read($kv); unset($kv->d['{s}:shop:guests']); $NOW += 400 * 86400; $n = $k->settle($st->eraser(), 20, true);
ok('LOST is not ended: STORE keeps all of it, and it is counted', $st->asked === [] && count($st->rows) === 5 && $n['lost'] === 5, $n); $NOW = \time();

echo "someone asks to be forgotten\n";
[$kv, $k, $seal, $st] = $make(); $o = '{s}:shop:a:' . $day(0) . ':orders'; $k->hSet($o, '1', 'Anna'); $k->hSet($o, '2', 'Bert'); $k->hSet('{s}:shop:guests', 'g1', 'Anna wine'); $k->hSet('{s}:shop:guests', 'g2', 'Bert beer'); $st->read($kv);
$k->forgetting(static function () use ($k, $o): void { $k->hSet($o, '1', 'someone'); $k->hDel('{s}:shop:guests', 'g1'); });
ok('their events leave this machine at once', array_column(array_values($kv->x['{s}:app:events']), 'id') === ['shop:guests|g2'] && $k->toErase() === 2);
$st->silent = true; $k->settle($st->eraser()); ok('STORE does not answer: still to do', $k->toErase() === 2); $st->silent = false;
$n = $k->settle($st->eraser()); $st->read($kv); $all = json_encode($st->events());
ok('STORE has no Anna left, the rest as it is now', !str_contains($all, 'Anna') && str_contains($all, 'Bert beer') && str_contains($all, 'someone') && str_contains($all, '"Bert') && $n['to_erase'] === 0, [$all, $n]);
$NOW += 700; $asked = count($st->asked); $k->settle($st->eraser()); $st->read($kv); $all = json_encode($st->events()); ok('a STORE that lagged is asked once more later, and told again what still stands', count($st->asked) === $asked + 2 && str_contains($all, 'someone') && str_contains($all, 'Bert beer') && !str_contains($all, 'Anna') && $kv->hGetAll('{s}:app:erase') === [], [$asked, count($st->asked)]);
$k->forgetting(static function () use ($k): void { $k->hDel('{s}:shop:guests', 'g2'); }); $st->read($kv); $asked = count($st->asked); $kv->groups = [['last-delivered-id' => '9999999999999-0', 'pending' => 0]]; $k->settle($st->eraser()); $alone = new Kept($kw = new Kv(), 's', $keep); $fresh = $alone->read(0); $alone->set('{s}:shop:settings', 'A'); ok('whether STORE reads along can be asked; with nothing told there is nothing to read', $k->read(0) && $fresh && !$alone->read(0)); ok('a STORE that is up to date is asked once', count($st->asked) === $asked + 1 && $kv->hGetAll('{s}:app:erase') === []);

[$kv, $k, $seal, $st] = $make(); $o = '{s}:shop:a:' . $day(0) . ':orders'; $k->hSet($o, '1', 'Anna'); $k->hSet('{s}:shop:guests', 'g2', 'Bert'); $k->delete($o); $st->read($kv); $kv->groups = [['last-delivered-id' => '9999999999999-0', 'pending' => 0]]; $k->settle($st->eraser(), 20, true); $asked = count($st->asked);
$k->forgetting(static function (): void {}); $k->settle($st->eraser()); ok('what was taken away just before goes at once too: nobody can look here any more', $asked === 0 && !str_contains(json_encode($st->events()), 'Anna') && str_contains(json_encode($st->events()), 'Bert'), $st->asked);

echo "a term somebody can change\n";
$term = 60; $k3 = $keep; $k3['keys']['shop:log']['days'] = static function () use (&$term): int { return $term; }; 
[$kv, , $seal, $st] = $make(); $k = new Kept($kv, 's', $k3, $seal); ok('may be asked each time', Kept::problems($k3) === []);
$T0 = strtotime('2026-09-10 12:00 UTC'); foreach (['2026-09-10', '2026-09-28', '2026-10-05', '2026-11-20'] as $d) { $NOW = strtotime("$d 12:00 UTC"); $k->xAdd('{s}:shop:log', '*', ['what' => $d]); } $st->read($kv); $at = static function () use ($st): array { return array_values(array_unique(array_map(static function (array $e): string { return json_decode($e['p'], true)['value']['what']; }, $st->events()))); };
$kv->groups = [['last-delivered-id' => '9999999999999-0', 'pending' => 0]]; $NOW = strtotime('2026-11-20 13:00 UTC'); $k->settle($st->eraser(), 20, true); ok('a log ends here by the day, at STORE when the whole month is past', count($kv->x['{s}:shop:log']) === 3 && $at() === ['2026-09-10', '2026-09-28', '2026-10-05', '2026-11-20'], $at());
$NOW = strtotime('2026-12-01 13:00 UTC'); $k->settle($st->eraser(), 20, true); ok('then that month, and nothing else', $at() === ['2026-10-05', '2026-11-20'], $at()); $n = count($st->asked); $k->settle($st->eraser(), 20, true); ok('asked once', count($st->asked) === $n);
$term = 5; $k->settle($st->eraser(), 20, true); ok('shortened: the rest that is past it', $at() === ['2026-11-20'] && count($kv->x['{s}:shop:log']) === 0, $at()); $NOW = \time();
[$kv, $k, $seal, $st] = $make(); $o = '{s}:shop:a:' . $day(0) . ':orders'; $k->hSet($o, '1', 'Anna'); $st->read($kv); $kv->groups = [['last-delivered-id' => '9999999999999-0', 'pending' => 0]]; $k->hSet('{s}:shop:a:' . $day(1) . ':orders', '1', 'Bea'); $st->read($kv); $k->over(static function () use ($k, $o, $day): void { $k->delete($o); $k->hSet('{s}:shop:a:' . $day(1) . ':orders', '1', ''); }); $n = $k->settle($st->eraser(), 20, true); ok('taken away because its time was over: no week to think, emptied as well', count($st->asked) === 2 && $n['lost'] === 0, [$st->asked, $n]);
[$kv, $k, $seal, $st] = $make(); $o = '{s}:shop:a:' . $day(0) . ':orders'; $k->hSet($o, '1', 'Anna'); $k->expire($o, 45 * 86400); $st->read($kv); $ex = static function () use ($st): int { $e = $st->events(); return (int)round(((int)end($e)['ex'] - \time()) / 86400); };
$was = [count($st->events()), $ex()]; $k->lasts($o, 90 * 86400); $k->settle($st->eraser(), 20, true); $st->read($kv); ok('a term made longer: STORE hears the new end, once', $ex() === 90 && count($st->events()) === $was[0] + 1, [$was, $ex(), count($st->events())]); $k->lasts($o, 90 * 86400); $k->settle($st->eraser(), 20, true); $st->read($kv); ok('and not again', count($st->events()) === $was[0] + 1);
[$kv, , $seal, $st] = $make(); $k = new Kept($kv, 's', ['parts' => [], 'keys' => ['shop:count' => ['as' => 'shop.count', 'days' => 90], 'shop:plain' => ['as' => 'shop.plain']], 'not' => []], $seal); $k->set('{s}:shop:count', 'old'); $k->set('{s}:shop:plain', 'old'); $st->read($kv); $kv->groups = [['last-delivered-id' => '9999999999999-0', 'pending' => 0]];
$k->forgetting(static function () use ($k): void { $k->set('{s}:shop:count', 'new'); }); $k->settle($st->eraser(), 20, true); $st->read($kv); $p = array_map(static function (array $e): string { return $e['t'] . ' ' . $e['p']; }, $st->events());
ok('something without a person in it, but with days: its earlier versions can go too', !in_array('app.shop.count {"value":"old"}', $p, true) && in_array('app.shop.count {"value":"new"}', $p, true) && in_array('app.shop.plain {"value":"old"}', $p, true), $p);

echo "back again\n";
[$kv, $k, $seal, $st] = $make(); $o = '{s}:shop:a:' . $day(0) . ':orders';
$k->set('{s}:shop:settings', '{"a":1}'); $k->set('{s}:shop:settings', '{"a":2,"b":"\"\\\\ é 😀"}'); $k->hSet($o, '1', 'Anna'); $k->hSet($o, '2', 'x'); $k->hSet($o, '2', ''); $k->expire($o, 45 * 86400); $k->setex('{s}:shop:b:' . $day(1) . ':day', 40 * 86400, 'quiet'); $k->hSet('{s}:people:mail', 'h|with|bars', 'p1'); $k->set('{s}:people:one:p1', 'Anna'); $k->hSet('{s}:shop:guests', 'gone', 'x'); $k->hDel('{s}:shop:guests', 'gone');
foreach (['a', 'b', 'c'] as $w) { $k->xAdd('{s}:shop:log', '*', ['what' => $w, '0' => 'n']); } $k->settle(null, 20, true); $st->read($kv); $was = $state($kv);
$new = new Kv(); $n = Kept::restore($new, 's', $st->events(), false, $NOW); ok('everything, byte for byte, from STORE alone', $state($new) === $was && $n['unread'] === 0, [$n, $was, $state($new)]);
ok('with the time it had left', abs($new->ttl($o) - 45 * 86400) < 5 && abs($new->ttl('{s}:shop:b:' . $day(1) . ':day') - 40 * 86400) < 5 && $new->ttl('{s}:shop:settings') === -1);
$k2 = new Kept($new, 's', $keep, new Seal()); $n = $k2->settle(null, 20, true); ok('and the next night has nothing to tell', [$n['told'], $n['lost']] === [0, 0], $n);
$new->set('{s}:shop:settings', 'newer'); Kept::restore($new, 's', $st->events(), false, $NOW); ok('what is here already is left alone, unless asked', $new->get('{s}:shop:settings') === 'newer' && count($new->x['{s}:shop:log']) === 3 && Kept::restore($new, 's', $st->events(), true, $NOW)['here'] >= 3 && $new->get('{s}:shop:settings') !== 'newer');
$late = new Kv(); $NOW += 50 * 86400; Kept::restore($late, 's', $st->events(), false, $NOW); ok('what ended meanwhile stays away', !$late->exists($o) && $late->get('{s}:people:one:p1') === 'Anna'); $NOW = \time();
$n = $k->compare($st->events(), $NOW); ok('held against what is here: the same, and nothing changes', $n['differ'] === [] && $n['only_there'] === [] && $n['only_here'] === [] && $n['unread'] === 0 && $n['same'] === 9, $n);
$kv->set('{s}:shop:settings', 'x'); $kv->hSet('{s}:shop:guests', 'new', 'y'); unset($kv->d['{s}:people:one:p1']); $n = $k->compare($st->events(), $NOW); ok('and it names what differs, is missing here, or never got there', [$n['differ'], $n['only_there'], $n['only_here']] === [['shop:settings'], ['people:one:p1'], ['shop:guests|new']], $n);
$shut = new Kv(); $n = Kept::restore($shut, 's', array_map(static function (array $e): array { if (isset($e['sc'])) { $e['p'] = '{}'; } return $e; }, $st->events()), false, $NOW); ok('a sealed row nobody opened is counted, not guessed', $n['unread'] === 3 && !$shut->exists('{s}:people:one:p1'), $n);

[$kv, $k, $seal, $st] = $make(); $k->hSet('{s}:people:mail', 'a', ''); $k->hSet('{s}:people:mail', 'b', 'x'); $k->hDel('{s}:people:mail', 'b'); $k->hSet('{s}:shop:guests', 'g', 'Anna'); $k->hSet('{s}:shop:guests', 'g', ''); $st->read($kv);
$new = new Kv(); Kept::restore($new, 's', $st->events(), false, $NOW); ok('emptied is not the same as gone: it comes back empty', $new->hGetAll('{s}:people:mail') === ['a' => ''], $new->d); $n = $k->compare($st->events(), $NOW); ok('and that is no difference', $n['differ'] === [] && $n['only_there'] === [] && $n['only_here'] === [], $n);
$NOW += 8 * 86400; $k->settle($st->eraser(), 20, true); $k->settle($st->eraser(), 20, true); $k->settle($st->eraser(), 20, true); ok('an emptied personal entry is erased there, once', count($st->asked) === 1 && !str_contains(json_encode($st->events()), 'Anna'), $st->asked); $NOW = \time();
[$kv, $k, $seal, $st] = $make(); $k->hSet('{s}:shop:guests', 'g', 'Anna'); $k->hSet('{s}:shop:guests', 'h', 'Bert'); $kv->hDel('{s}:shop:guests', 'g'); $n = $k->settle(null, 20, true); $m = $k->letGo(); $o = $k->settle(null, 20, true); ok('missing on purpose after all: said once, then it is over', [$n['lost'], $m, $o['lost']] === [1, 1, 0], [$n, $m, $o]);

echo "the declaration\n";
ok('this one holds', Kept::problems($keep) === [], Kept::problems($keep));
foreach (['an unknown part' => ['keys' => ['a:{q}' => ['as' => 'a.b']]], 'no name' => ['keys' => ['a:b' => []]], 'one name twice' => ['keys' => ['a:b' => ['as' => 'a.b'], 'a:c' => ['as' => 'a.b']]], 'its own books' => ['keys' => ['app:kept' => ['as' => 'a.b']]], 'a word it does not know' => ['keys' => ['a:b' => ['as' => 'a.b', 'seal' => true]]], 'a reason that is missing' => ['keys' => ['a:b' => ['as' => 'a.b']], 'not' => ['c' => '']], 'nothing' => []] as $what => $bad) { ok("refused: $what", Kept::problems($bad) !== []); }
ok('every key is spoken of, or is a gap', Kept::speaksOf($keep, 'shop:a:' . $day(0) . ':orders') && Kept::speaksOf($keep, 'shop:cache:x:y') && Kept::speaksOf($keep, 'app:kept') && !Kept::speaksOf($keep, 'shop:new'));

echo "$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
}
