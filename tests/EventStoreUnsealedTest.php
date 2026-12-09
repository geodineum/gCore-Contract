<?php
declare(strict_types=1);
// php tests/EventStoreUnsealedTest.php — personal fields are kept sealed or not at all: without STORE's key an event that
// carries them is refused (nothing written) unless the caller said this is a test or dev machine (allowUnsealed).
require __DIR__ . '/../src/Events/Sealer.php';
require __DIR__ . '/../src/Events/EventStore.php';
use gCore\Contracts\Events\EventStore;

$pass = 0; $fail = 0;
function ok(string $w, bool $c): void { global $pass, $fail; $c ? $pass++ : $fail++; printf("  %-4s %s\n", $c ? 'ok' : 'FAIL', $w); }
final class Kv {
    public array $x = [];
    public function get($k) { return false; } public function set($k, $v, $t = null) { return true; } public function delete($k) { return 1; }
    public function hSet($k, $f, $v) { return 1; } public function hGetAll($k) { return []; } public function fcall($f, $k, $a) { return 1; }
    public function xAdd($k, $id, array $f) { $this->x[$k][] = $f; return '1-' . count($this->x[$k]); }
    public function xRange($k, $a, $b, $c = null) { return $this->x[$k] ?? []; }
}
final class Clk { public function nowMs(): int { return 1793700000000; } }
final class St extends EventStore {}
$state = ['name' => 'Ana de Vries', 'email' => 'ana@example.invalid', 'role' => 'chef'];

$kv = new Kv(); $s = new St($kv, new Clk(), 'onb');
$refused = null; try { $s->event('site', 'person.added', 'p1', 1, ['kind' => 'staff', 'id' => 'x'], $state, ['name', 'email']); } catch (\Throwable $e) { $refused = $e->getMessage(); }
ok('no sealer, not allowed: refused, naming the missing key', $refused !== null && str_contains($refused, "STORE's public seal key is not readable here"));
ok('and nothing is written, in clear or otherwise', $kv->x === []);
ok('keepsPersonalData says no', $s->keepsPersonalData() === false && $s->sealing() === false);
$s->event('site', 'room.added', 'r1', 1, ['kind' => 'staff', 'id' => 'x'], ['room' => 'Ruimte 2'], ['name', 'email']);
ok('an event without personal fields is written as before', count($kv->x['{site}:onb:events'] ?? []) === 1 && !isset($kv->x['{site}:onb:events'][0]['sx']));

$kv2 = new Kv(); $d = new St($kv2, new Clk(), 'onb', null, null, true);
$d->event('site', 'person.added', 'p1', 1, ['kind' => 'staff', 'id' => 'x'], $state, ['name', 'email']);
$e = $kv2->x['{site}:onb:events'][0];
ok('allowUnsealed (a test or dev machine): written, the fields named as personal', $d->keepsPersonalData() && $e['sx'] === 'name,email' && str_contains($e['p'], 'Ana de Vries') && !isset($e['sc']));
ok('sj is prefixed with <site>. when bare id', $e['sj'] === 'site.p1');

$d->event('site', 'order.created', 'o1', 1, ['kind' => 'staff', 'id' => 'x'], $state + ['subject' => 'site.o1'], ['name', 'email']);
ok('sj is not double-prefixed when subject already starts with <site>.', $kv2->x['{site}:onb:events'][1]['sj'] === 'site.o1');

$d->event('site', 'review.submitted', 'rev1', 1, ['kind' => 'staff', 'id' => 'x'], $state + ['subject' => 'agt_9'], ['name']);
ok('sj prefixes bare subject with <site>.', $kv2->x['{site}:onb:events'][2]['sj'] === 'site.agt_9');

$d->event('site', 'booking.created', 'bk1', 1, ['kind' => 'staff', 'id' => 'x'], $state + ['customer' => 'cust_4'], ['name']);
ok('sj prefixes bare customer with <site>.', $kv2->x['{site}:onb:events'][3]['sj'] === 'site.cust_4');

$d->event('site', 'inv.set', 'inv1', 1, ['kind' => 'staff', 'id' => 'x'], $state + ['agent' => 'agt_2'], ['name']);
ok('sj prefixes bare agent with <site>.', $kv2->x['{site}:onb:events'][4]['sj'] === 'site.agt_2');
echo "== $pass ok, $fail failed\n"; exit($fail > 0 ? 1 : 0);
