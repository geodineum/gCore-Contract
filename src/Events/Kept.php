<?php
declare(strict_types=1);

namespace gCore\Contracts\Events;

/**
 * A site's storage that keeps what the site names at Geodineum-STORE. An app writes as it always did; a write to a named
 * key is an event on {site}:app:events first (pz=1, kind app.<as>), then the value.
 *
 *   ['parts' => ['r' => ['one', 'two'], 'd' => 46, 'a' => 'portal:email'],
 *    'keys'  => ['shop:{r}:{d}:orders' => ['as' => 'shop.orders', 'sealed' => true, 'one' => 'shop:{r}:{d}', 'days' => 45], ...],
 *    'not'   => ['shop:cache:*' => 'asked again']]
 *
 * A part is a list, a number of days back from today, or a hash whose values are the names. `sealed`: personal or secret,
 * leaves this process only sealed to STORE's key; without that key it is owed and said, never written in clear. `one`: what
 * is erased at STORE together (default the entry itself). `days`: how long the key lives here, when a hash says it with expire().
 * `stream`: an append-only stream, each entry kept once; with `days` it ends by the month, here and at STORE. `days` may be
 * a callable: asked when it is needed, for a term somebody can change.
 *
 * What ends here ends there: an entry that is sealed or has `days`, and was taken away or whose time is over, is erased at STORE (settle()). One that
 * is missing without either is lost, not ended: it stays at STORE and settle() counts it. STORE never stands in the way of
 * a write: what could not be told yet is owed, and told later.
 *
 * Only calls gNode-Client's storage has. {site}:app:kept holds per entry what STORE was last told; :app:owed what it must still
 * be told; :app:erase what it must erase.
 */
final class Kept
{
    public const EVENTS = 'app:events';
    private const LEDGER = 'app:kept';
    private const OWED = 'app:owed';
    private const ERASE = 'app:erase';
    /** Per stream the last month STORE was asked to erase. */
    private const MONTHS = 'app:months';
    private const DAY = 86400;
    /** A value taken away by mistake can be put back this long; what someone asked to forget goes at once (forgetting()). */
    public const GRACE_DAYS = 7;
    /** STORE keeps two years: what never changes is told again well before that. */
    private const AGAIN_DAYS = 300;
    /** Each seal is a process: more in one request are owed, and told after the answer. */
    private const SEALS_INLINE = 40;
    private const EVENTS_DAYS = 14;

    /** @var object */
    private $kv;
    /** @var string */
    private $site;
    /** @var array<string,array> pattern => rule */
    private $rules = [];
    /** @var array<string,mixed> */
    private $parts;
    /** @var Sealer|null */
    private $sealer;
    /** @var callable(): string */
    private $by;
    /** @var bool */
    private $unsealed;
    /** @var array<string,array{0:string,1:array}|null> */
    private $known = [];
    /** @var int */
    private $seals = 0;
    /** @var array<string,true>|null subjects touched while forgetting */
    private $forgetting = null;
    /** @var bool what is taken away now has had its time: no days to think */
    private $over = false;
    /** @var bool */
    private $owing = false;

    /** @param callable|null $by fn(): string, who acts ("acct:<id>"), asked when an event is written */
    public function __construct(object $kv, string $site, array $keep, ?Sealer $sealer = null, ?callable $by = null, bool $unsealed = false)
    {
        if (($why = self::problems($keep)) !== []) {
            throw new \InvalidArgumentException($why[0]);
        }
        $this->kv = $kv;
        $this->site = $site;
        $this->parts = (array)($keep['parts'] ?? []);
        $this->sealer = $sealer;
        $this->by = $by ?? static function (): string { return 'system'; };
        $this->unsealed = $unsealed;
        foreach ($keep['keys'] as $pattern => $rule) {
            $this->rules[$pattern] = $rule + ['re' => self::re((string)$pattern), 'sealed' => false, 'stream' => false, 'days' => 0, 'one' => ''];
        }
    }

    /** What is wrong with a declaration, for a deploy check. @return string[] */
    public static function problems(array $keep): array
    {
        $out = [];
        $parts = (array)($keep['parts'] ?? []);
        foreach ($parts as $name => $p) {
            $list = is_array($p) && array_filter($p, 'is_string') === $p && $p !== [];
            if (!preg_match('/\A[a-z]\z/', (string)$name) || !($list || (is_int($p) && $p > 0 && $p <= 800) || (is_string($p) && $p !== ''))) {
                $out[] = "keep: part '{$name}' is a list of names, a number of days or a hash of the site";
            }
        }
        if (!is_array($keep['keys'] ?? null) || $keep['keys'] === []) {
            return array_merge($out, ['keep: keys must name what is kept']);
        }
        $kinds = [];
        foreach ($keep['keys'] as $pattern => $r) {
            $named = preg_match_all('/\{([a-z])\}/', (string)$pattern, $m) ? $m[1] : [];
            $one = preg_match_all('/\{([a-z])\}/', (string)($r['one'] ?? ''), $m) ? $m[1] : [];
            if (!is_string($pattern) || !preg_match('/\A[a-z0-9_]+(:([A-Za-z0-9_.-]+|\{[a-z]\}))+\z/', $pattern) || strncmp($pattern, 'app:', 4) === 0 || array_diff($named, array_keys($parts)) !== []) {
                $out[] = "keep: '{$pattern}' is not a key of the site with known parts";
            }
            if (!is_array($r) || !preg_match('/\A[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*){0,3}\z/', (string)($r['as'] ?? ''))
                || array_diff(array_keys($r), ['as', 'sealed', 'one', 'days', 'stream']) !== [] || array_diff($one, $named) !== []) {
                $out[] = "keep: '{$pattern}' needs 'as' => 'app.thing', and may have sealed, one, days, stream";
            } elseif (isset($kinds[$r['as']])) {
                $out[] = "keep: '{$pattern}' and '{$kinds[$r['as']]}' have the same name '{$r['as']}'";
            }
            $kinds[(string)($r['as'] ?? '')] = (string)$pattern;
        }
        foreach ((array)($keep['not'] ?? []) as $pattern => $why) {
            if (!is_string($pattern) || !is_string($why) || trim($why) === '') {
                $out[] = "keep: 'not' says why, per key ('cache:*' => 'asked again')";
            }
        }
        return $out;
    }

    /** Whether the declaration speaks of a key ({site}: left out): kept, or said why not. A key nobody speaks of is a gap. */
    public static function speaksOf(array $keep, string $key): bool
    {
        foreach (array_keys((array)($keep['keys'] ?? [])) as $p) {
            if (preg_match(self::re((string)$p), $key) === 1) {
                return true;
            }
        }
        foreach (array_keys((array)($keep['not'] ?? [])) as $p) {
            if (preg_match('/\A' . str_replace('\*', '.*', preg_quote((string)$p, '/')) . '\z/', $key) === 1) {
                return true;
            }
        }
        return strncmp($key, 'app:', 4) === 0;
    }

    private static function re(string $pattern): string
    {
        return '/\A' . preg_replace('/\\\\\{([a-z])\\\\\}/', '(?P<$1>[^:|]+)', preg_quote($pattern, '/')) . '\z/';
    }

    // ---- the writes ----

    public function set(string $key, $value, ?int $expiration = null): bool
    {
        return $this->write($key, null, (string)$value, (int)$expiration, function () use ($key, $value, $expiration): bool {
            return $expiration === null || $expiration === 0 ? (bool)$this->kv->set($key, $value) : (bool)$this->kv->set($key, $value, $expiration);
        });
    }

    public function setex(string $key, int $ttl, $value): bool
    {
        return $this->write($key, null, (string)$value, $ttl, function () use ($key, $ttl, $value): bool {
            return (bool)$this->kv->setex($key, $ttl, $value);
        });
    }

    public function hSet(string $key, string $field, $value): bool
    {
        return $this->write($key, $field, (string)$value, 0, function () use ($key, $field, $value): bool {
            return (bool)$this->kv->hSet($key, $field, $value);
        });
    }

    public function hDel(string $key, string $field): bool
    {
        return $this->write($key, $field, null, 0, function () use ($key, $field): bool {
            return (bool)$this->kv->hDel($key, $field);
        });
    }

    public function delete(string $key): bool
    {
        [$suffix, $rule] = $this->rule($key) ?? ['', null];
        if ($rule === null || $rule['stream']) {
            return (bool)$this->kv->delete($key);
        }
        $fields = $this->fieldsOf($key, $suffix);
        $ok = $fields === null ? $this->write($key, null, null, 0, function () use ($key): bool { return (bool)$this->kv->delete($key); }) : (bool)$this->kv->delete($key);
        foreach ($fields ?? [] as $f) {
            $this->write($key, $f, null, 0, static function (): bool { return true; });
        }
        return $ok;
    }

    public function mset(array $keyValues): bool
    {
        $ok = true;
        foreach ($keyValues as $k => $v) {
            $ok = $this->set((string)$k, $v) && $ok;
        }
        return $ok;
    }

    public function xAdd(string $key, string $id, array $fields): string
    {
        $at = (string)$this->kv->xAdd($key, $id, $fields);
        $r = $this->rule($key);
        if ($r !== null && $r[1]['stream']) {
            $this->quietly($r[0], function () use ($r, $key): void { $this->follow($r[0], $r[1], $key, 200); });
        }
        return $at;
    }

    public function incr(string $key)
    {
        $n = $this->kv->incr($key);
        if (($r = $this->rule($key)) !== null) {
            $this->owe($r[0]);
        }
        return $n;
    }

    // ---- as they are ----

    public function get(string $key) { return $this->kv->get($key); }
    public function exists(string $key): bool { return (bool)$this->kv->exists($key); }
    public function hGet(string $key, string $field) { return $this->kv->hGet($key, $field); }
    public function hGetAll(string $key): array { return (array)$this->kv->hGetAll($key); }
    public function expire(string $key, int $ttl): bool { return (bool)$this->kv->expire($key, $ttl); }
    /** expire() for a key whose term was changed: STORE is told the new end as well (settle()), or a restore would still go by the old one. */
    public function lasts(string $key, int $ttl): bool
    {
        $ok = (bool)$this->kv->expire($key, $ttl);
        $r = $ok ? $this->rule($key) : null;
        if ($r !== null && !$r[1]['stream']) {
            $until = intdiv(time() + $ttl, self::DAY) + 1;
            foreach ($this->fieldsOf($key, $r[0]) ?? [null] as $f) {
                $entry = $f === null ? $r[0] : $r[0] . '|' . $f;
                $l = $this->line($entry);
                if ($l !== null && !$l['gone'] && abs($l['until'] - $until) > 1) {
                    $this->kv->hSet($this->k(self::LEDGER), $entry, $l['v'] . '|-|' . $l['day'] . '|' . $until . '|' . $l['sj'] . '|');
                    $this->owe($entry);
                }
            }
        }
        return $ok;
    }

    public function ttl(string $key): int { return (int)$this->kv->ttl($key); }
    public function mget(array $keys): array { return $this->kv->mget($keys); }
    public function pfAdd(string $key, array $elements): bool { return (bool)$this->kv->pfAdd($key, $elements); }
    public function fcall(string $function, array $keys, array $args) { return $this->kv->fcall($function, $keys, $args); }
    public function fcallRo(string $function, array $keys, array $args) { return $this->kv->fcallRo($function, $keys, $args); }
    public function publish(string $channel, string $message): int { return (int)$this->kv->publish($channel, $message); }
    public function xRange(string $key, string $start = '-', string $end = '+', ?int $count = null): array { return $this->kv->xRange($key, $start, $end, $count); }
    public function xRevRange(string $key, string $end = '+', string $start = '-', ?int $count = null): array { return $this->kv->xRevRange($key, $end, $start, $count); }
    public function xTrim(string $key, int $maxlen, bool $approximate = false): int { return (int)$this->kv->xTrim($key, $maxlen, $approximate); }
    public function xDel(string $key, array $ids): int { return (int)$this->kv->xDel($key, $ids); }
    public function xRead(array $streams, int $count = 1, ?int $block = null): array { return $this->kv->xRead($streams, $count, $block); }
    public function xInfo(string $subcommand, string $key, ?string $group = null): array { return $this->kv->xInfo($subcommand, $key, $group); }
    public function isConnected(): bool { return (bool)$this->kv->isConnected(); }
    public function ping(): bool { return (bool)$this->kv->ping(); }
    /** @return mixed whatever else the storage can do */
    public function __call(string $name, array $args) { return $this->kv->$name(...$args); }

    /** The storage itself: a write through it is not kept. For a restore and for tests. */
    public function inner(): object { return $this->kv; }

    // ---- forgetting ----

    /**
     * Everything $work changes is someone's who must be forgotten: of those entries STORE erases every earlier version, and is
     * told the present one again. What was taken away before goes now as well: nobody can look here any more whether it held them.
     *
     * @return mixed what $work returns
     */
    public function forgetting(callable $work)
    {
        $outer = $this->forgetting;
        $this->forgetting = [];
        try {
            return $work();
        } finally {
            $touched = $this->forgetting + ($outer === null ? $this->ended(0) : []);
            $this->forgetting = $outer === null ? null : $outer + $touched;
            unset($touched['']);
            foreach (array_keys($touched) as $subject) {
                $this->kv->hSet($this->k(self::ERASE), (string)$subject, '0');
            }
            $this->dropEvents($touched);
        }
    }

    /** What $work takes away has had its time: STORE erases it with the next settle(). @return mixed what $work returns */
    public function over(callable $work)
    {
        $was = $this->over;
        $this->over = true;
        try {
            return $work();
        } finally {
            $this->over = $was;
        }
    }

    /** How much STORE has yet to erase. */
    public function toErase(): int
    {
        return count(array_filter((array)$this->kv->hGetAll($this->k(self::ERASE)), static function ($v): bool { return $v === '0'; }));
    }

    // ---- what is still to be done ----

    /** What is missing here is missing on purpose after all: it is taken away from now on. @return int how many entries */
    public function letGo(): int
    {
        $n = 0;
        foreach ($this->ledger() as $entry => $l) {
            if (!$l['gone'] && !($l['until'] > 0 && intdiv(time(), self::DAY) > $l['until']) && $this->valueOf($entry) === null) {
                $this->owe($entry);
                $n += $this->tell($entry) ? 1 : 0;
            }
        }
        return $n;
    }

    /** True when this object left something to tell STORE: call settle() after the answer. */
    public function owing(): bool { return $this->owing; }

    /**
     * Works off what is owed and what must be erased; with $whole also every named key: an entry STORE was never told, or told
     * differently, is told; what ended here is erased there; what is missing is counted.
     *
     * @param callable|null $erase fn(string $subject): bool, throws when STORE does not answer
     * @return array{told:int, owed:int, erased:int, to_erase:int, lost:int, kept:int}
     */
    public function settle(?callable $erase = null, int $seconds = 20, bool $whole = false): array
    {
        $until = microtime(true) + $seconds;
        $n = ['told' => 0, 'owed' => 0, 'erased' => 0, 'to_erase' => 0, 'lost' => 0, 'kept' => 0];
        $this->seals = -1000000;
        foreach (array_keys((array)$this->kv->hGetAll($this->k(self::OWED))) as $entry) {
            if (microtime(true) > $until) {
                break;
            }
            $n['told'] += $this->tell((string)$entry) ? 1 : 0;
        }
        if ($whole) {
            $n = $this->whole($until, $n);
        }
        $n['erased'] = $this->erase($erase, $until, $n);
        if ($whole) {
            $this->tidy();
        }
        $n['owed'] = count((array)$this->kv->hGetAll($this->k(self::OWED)));
        $n['to_erase'] = $this->toErase();
        $this->owing = $n['owed'] > 0;
        $this->seals = 0;
        return $n;
    }

    /** @param array<string,int> $n @return array<string,int> */
    private function whole(float $until, array $n): array
    {
        $today = intdiv(time(), self::DAY);
        $ledger = $this->ledger();
        $here = [];
        foreach ($this->rules as $pattern => $rule) {
            foreach ($this->expand((string)$pattern) as $suffix) {
                $key = $this->k($suffix);
                if ($rule['stream']) {
                    $this->quietly($suffix, function () use ($suffix, $rule, $key, $until): void { $this->follow($suffix, $rule, $key, 100000, $until); });
                    $this->endMonths($suffix, $this->days($rule), $key);
                    continue;
                }
                foreach ($this->values($key, $rule) as $field => $value) {
                    $entry = $field === '' ? $suffix : $suffix . '|' . $field;
                    $here[$entry] = true;
                    $l = $ledger[$entry] ?? null;
                    if ($l !== null && $l['h'] === self::mark((string)$value) && $today - $l['day'] < self::AGAIN_DAYS) {
                        continue;
                    }
                    if (microtime(true) > $until) {
                        $this->owe($entry);
                    } else {
                        $n['told'] += $this->tell($entry) ? 1 : 0;
                    }
                }
            }
        }
        $missing = [];
        foreach (array_keys($this->ended(self::GRACE_DAYS, $here, $missing)) as $subject) {
            if ($subject !== '') {
                $this->kv->hSet($this->k(self::ERASE), (string)$subject, '0');
                continue;
            }
            foreach ($ledger as $entry => $l) {
                if ($l['sj'] === '' && $l['gone'] && $today - $l['day'] >= self::GRACE_DAYS && !$this->present($entry)) {
                    $this->kv->hDel($this->k(self::LEDGER), $entry);
                }
            }
        }
        $n['kept'] = count($ledger);
        $n['lost'] = count($missing);
        if ($missing !== []) {
            error_log("kept: {$this->site}: " . count($missing) . ' entries are gone here without being taken away, for example ' . explode('|', $missing[0])[0] . '; STORE still has them');
        }
        return $n;
    }

    /**
     * The subjects of which nothing is left here: taken away at least $grace days ago, or their time over. What is missing without
     * either is lost, and holds its subject.
     *
     * @param array<string,true> $here entries known to be here @param string[] $missing
     * @return array<string,true>
     */
    private function ended(int $grace, array $here = [], array &$missing = []): array
    {
        $today = intdiv(time(), self::DAY);
        $alive = $ended = [];
        foreach ($this->ledger() as $entry => $l) {
            if (isset($here[$entry]) || $this->present($entry)) {
                $alive[$l['sj']] = true;
            } elseif ($l['gone'] ? $today - $l['day'] >= $grace : ($l['until'] > 0 && $today > $l['until'])) {
                $ended[$l['sj']] = true;
            } else {
                $alive[$l['sj']] = $l['sj'] !== '';
                $l['gone'] || $missing[] = $entry;
            }
        }
        $alive = array_filter($alive);
        unset($alive['']);
        return array_diff_key($ended, $alive);
    }

    /**
     * Once STORE has written all it was told, or an earlier version would land behind the erasure. A STORE that lags is asked now
     * and once more after ten minutes.
     *
     * @param array<string,int> $n
     */
    private function erase(?callable $erase, float $until, array &$n): int
    {
        $done = 0;
        if ($erase === null) {
            return 0;
        }
        $marks = (array)$this->kv->hGetAll($this->k(self::ERASE));
        $ledger = $marks === [] ? [] : $this->ledger();
        $level = $marks !== [] && $this->level(min($until, microtime(true) + 3));
        foreach ($marks as $subject => $since) {
            $again = $since !== '0';
            if (microtime(true) > $until || ($again && time() - (int)$since < 600)) {
                continue;
            }
            try {
                if (!$erase($this->site . '.k.' . $subject)) {
                    continue;
                }
            } catch (\Throwable $e) {
                error_log("kept: {$this->site}: STORE did not erase: " . $e->getMessage());
                break;
            }
            $done++;
            $again || $level ? $this->kv->hDel($this->k(self::ERASE), (string)$subject) : $this->kv->hSet($this->k(self::ERASE), (string)$subject, (string)time());
            foreach ($ledger as $entry => $l) {
                if ($l['sj'] !== (string)$subject) {
                    continue;
                }
                if ($this->present($entry)) {
                    $this->kv->hSet($this->k(self::LEDGER), $entry, $l['v'] . '|-|' . $l['day'] . '|' . $l['until'] . '|' . $l['sj'] . '|');
                    $this->owe($entry);
                } elseif ($again || $level || $l['gone'] || $l['until'] > 0) {
                    $this->kv->hDel($this->k(self::LEDGER), $entry);
                }
            }
        }
        foreach ($done > 0 ? array_keys((array)$this->kv->hGetAll($this->k(self::OWED))) : [] as $entry) {
            $n['told'] += microtime(true) < $until && $this->tell((string)$entry) ? 1 : 0;
        }
        return $done;
    }

    // ---- one entry ----

    /** @param string|null $value null: taken away */
    private function write(string $key, ?string $field, ?string $value, int $ttl, callable $do): bool
    {
        $r = $this->rule($key);
        if ($r === null || $r[1]['stream']) {
            return $do();
        }
        [$suffix, $rule] = $r;
        $entry = $field === null ? $suffix : $suffix . '|' . $field;
        if ($this->forgetting !== null) {
            if ($rule['sealed'] || $rule['days'] !== 0) {
                $this->forgetting[$this->subject($suffix, $field, $rule)] = true;
            }
            $this->owe($entry);
            return $do();
        }
        $token = bin2hex(random_bytes(12));
        $held = $this->hold($entry, $token);
        try {
            $l = $this->line($entry);
            if ($this->known($rule, $value, $l)) {
                return $do();
            }
            $told = $held && $this->event($entry, $suffix, $field, $rule, $value, $ttl, $l);
            $ok = $do();
            $told ?: $this->owe($entry);
            return $ok;
        } finally {
            $held && $this->free($entry, $token);
        }
    }

    /** What is here now, to STORE. */
    private function tell(string $entry): bool
    {
        [$suffix, $field] = array_pad(explode('|', $entry, 2), 2, null);
        $r = $this->rule($this->k($suffix));
        if ($r === null) {
            $this->kv->hDel($this->k(self::OWED), $entry);
            return false;
        }
        if ($r[1]['stream']) {
            return $this->quietly($suffix, function () use ($suffix, $r): void { $this->follow($suffix, $r[1], $this->k($suffix), 100000); $this->kv->hDel($this->k(self::OWED), $suffix); });
        }
        $token = bin2hex(random_bytes(12));
        if (!$this->hold($entry, $token)) {
            return false;
        }
        try {
            $value = $this->valueOf($entry);
            $l = $this->line($entry);
            $same = $this->known($r[1], $value, $l) && ($l === null || $value === null || intdiv(time(), self::DAY) - $l['day'] < self::AGAIN_DAYS);
            if (!$same && !$this->event($entry, $suffix, $field, $r[1], $value, $this->left($this->k($suffix)), $l)) {
                return false;
            }
            $this->kv->hDel($this->k(self::OWED), $entry);
            return !$same;
        } finally {
            $this->free($entry, $token);
        }
    }

    /** Nothing to tell: STORE has this value, or it never had one and there is none. An emptied personal entry says no more than a missing one. */
    private function known(array $rule, ?string $value, ?array $l): bool
    {
        return $l === null ? $value === null || ($value === '' && $rule['sealed']) : $l['h'] === self::mark($value);
    }

    /** @param array|null $l what STORE was last told */
    private function event(string $entry, string $suffix, ?string $field, array $rule, ?string $value, int $ttl, ?array $l): bool
    {
        try {
            $sealed = $rule['sealed'] && (string)$value !== '';
            if ($sealed && $this->sealer === null && !$this->unsealed) {
                throw new \RuntimeException("STORE's public key is not readable here");
            }
            if ($sealed && $this->sealer !== null && ++$this->seals > self::SEALS_INLINE) {
                return false;
            }
            $stream = $this->k(self::EVENTS);
            $kind = 'app.' . $rule['as'];
            $v = (int)($l['v'] ?? 0) + 1;
            $now = time();
            $days = $this->days($rule);
            $ends = $ttl > 0 ? $now + $ttl : ($days > 0 ? $now + $days * self::DAY : 0);
            $subject = $rule['sealed'] || $rule['days'] !== 0 ? $this->subject($suffix, $field, $rule) : '';
            $e = ['pz' => '1', 't' => $kind, 'id' => $entry, 'v' => (string)$v, 'y' => $field === null ? 's' : 'h', 'op' => $value === null ? 'gone' : 'set',
                'by' => ($this->by)(), 'ts' => (string)(int)floor(microtime(true) * 1000)];
            if ($ends > 0) {
                $e['ex'] = (string)$ends;
            }
            if ($subject !== '') {
                $e['sj'] = $this->site . '.k.' . $subject;
            }
            $p = (string)json_encode($value === null ? new \stdClass() : ['value' => $value], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if ($sealed && $this->sealer !== null) {
                $e += ['sx' => 'value', 'sc' => $this->sealer->seal($p, Sealer::context($stream, $kind, $entry, $v)), 'p' => '{}'];
            } else {
                $e['p'] = $p;
            }
            if ((string)$this->kv->xAdd($stream, '*', $e) === '') {
                throw new \RuntimeException('the stream took nothing');
            }
            $gone = $value === null || ($value === '' && $rule['sealed']);
            $this->kv->hSet($this->k(self::LEDGER), $entry, implode('|', [$v, self::mark($value), intdiv($now, self::DAY) - ($gone && $this->over ? self::GRACE_DAYS : 0), $ends > 0 ? intdiv($ends, self::DAY) + 1 : 0, $subject, $gone ? 'gone' : '']));
            return true;
        } catch (\Throwable $e) {
            if (!$this->owing) {
                error_log("kept: {$this->site}: {$suffix} is here and not at STORE yet: " . $e->getMessage());
            }
            return false;
        }
    }

    /** Every entry of a stream STORE was not told yet, in order. */
    private function follow(string $suffix, array $rule, string $key, int $most, ?float $until = null): void
    {
        $token = bin2hex(random_bytes(12));
        if (!$this->hold($suffix, $token)) {
            throw new \RuntimeException('busy');
        }
        try {
            $last = (string)$this->kv->hGet($this->k(self::LEDGER), $suffix);
            $from = preg_match('/\A\d+-\d+\z/', explode('|', $last)[1] ?? '') ? explode('|', $last)[1] : '';
            while ($most > 0 && ($until === null || microtime(true) < $until)) {
                $rows = (array)$this->kv->xRange($key, $from === '' ? '-' : '(' . $from, '+', min(200, $most));
                if ($rows !== [] && (string)$this->kv->hGet($this->k(self::MONTHS), $suffix) === '') {
                    $this->kv->hSet($this->k(self::MONTHS), $suffix, self::month((int)array_key_first($rows), -1));
                }
                foreach ($rows as $at => $fields) {
                    $this->kv->xAdd($this->k(self::EVENTS), '*', ['pz' => '1', 't' => 'app.' . $rule['as'], 'id' => $suffix . '|' . $at, 'v' => '1', 'y' => 'x', 'op' => 'set',
                        'by' => ($this->by)(), 'ts' => explode('-', (string)$at)[0], 'sj' => $this->site . '.k.' . self::monthOf($suffix, self::month((int)$at)), 'p' => (string)json_encode(['value' => $fields], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT)]);
                    $this->kv->hSet($this->k(self::LEDGER), $suffix, '1|' . $at . '|' . intdiv(time(), self::DAY) . '|0||');
                    $from = (string)$at;
                }
                $most -= count($rows);
                if (count($rows) < 200) {
                    return;
                }
            }
        } finally {
            $this->free($suffix, $token);
        }
    }

    /** Past its days an entry goes here, and at STORE a whole month at a time, once all of it is past them. */
    private function endMonths(string $suffix, int $days, string $key): void
    {
        if ($days < 1) {
            return;
        }
        $cut = (time() - $days * self::DAY) * 1000;
        while (($rows = (array)$this->kv->xRange($key, '-', $cut . '-0', 500)) !== []) {
            $this->kv->xDel($key, array_map('strval', array_keys($rows)));
        }
        $done = (string)$this->kv->hGet($this->k(self::MONTHS), $suffix);
        $last = self::month($cut, -1);
        for ($m = $done === '' ? $last : self::month(strtotime($done . '-15 UTC') * 1000, 1); $m <= $last; $m = self::month(strtotime($m . '-15 UTC') * 1000, 1)) {
            $this->kv->hSet($this->k(self::ERASE), self::monthOf($suffix, $m), '0');
            $this->kv->hSet($this->k(self::MONTHS), $suffix, $m);
        }
    }

    /** The month a moment (ms) lies in, or one before or after it. */
    private static function month(int $ms, int $on = 0): string
    {
        return (new \DateTimeImmutable('@' . intdiv($ms, 1000)))->modify('first day of this month')->modify(($on < 0 ? '' : '+') . $on . ' month')->format('Y-m');
    }

    private static function monthOf(string $suffix, string $month): string
    {
        return substr(hash('sha256', $suffix . '|' . $month), 0, 32);
    }

    private function days(array $rule): int
    {
        return is_int($rule['days']) ? $rule['days'] : (int)($rule['days'])();
    }

    private function quietly(string $entry, callable $work): bool
    {
        try {
            $work();
            return true;
        } catch (\Throwable $e) {
            $this->owe($entry);
            error_log("kept: {$this->site}: {$entry} is here and not at STORE yet: " . $e->getMessage());
            return false;
        }
    }

    private function owe(string $entry): void
    {
        $this->owing = true;
        $this->kv->hSet($this->k(self::OWED), $entry, '1');
    }

    /** Of one entry at a time one writer tells STORE, so the last event is the last value; who cannot have it owes it. */
    private function hold(string $entry, string $token): bool
    {
        try {
            for ($i = 0; $i < 20; $i++) {
                if ((int)$this->kv->fcall('GNODE_LOCK_ACQUIRE', [$this->k('app:lock:' . self::mark($entry))], [$this->site, $token, 10]) === 1) {
                    return true;
                }
                usleep(20000);
            }
        } catch (\Throwable $e) {
            error_log("kept: {$this->site}: no lock: " . $e->getMessage());
        }
        return false;
    }

    private function free(string $entry, string $token): void
    {
        try {
            $this->kv->fcall('GNODE_LOCK_RELEASE', [$this->k('app:lock:' . self::mark($entry))], [$this->site, $token]);
        } catch (\Throwable $e) {
            // it ends by itself
        }
    }

    // ---- small things ----

    private function k(string $suffix): string { return '{' . $this->site . '}:' . $suffix; }

    private static function mark(?string $s): string { return $s === null ? 'gone' : substr(hash('sha256', $s), 0, 20); }

    /** @return array{0:string,1:array}|null the key without its site, and its rule */
    private function rule(string $key): ?array
    {
        if (array_key_exists($key, $this->known)) {
            return $this->known[$key];
        }
        $head = '{' . $this->site . '}:';
        $found = null;
        if (strncmp($key, $head, strlen($head)) === 0) {
            $suffix = substr($key, strlen($head));
            foreach ($this->rules as $rule) {
                if (preg_match($rule['re'], $suffix) === 1) {
                    $found = [$suffix, $rule];
                    break;
                }
            }
        }
        if (count($this->known) > 2000) {
            $this->known = [];
        }
        return $this->known[$key] = $found;
    }

    private function subject(string $suffix, ?string $field, array $rule): string
    {
        $one = $rule['one'] === '' ? $suffix . ($field === null ? '' : '|' . $field) : $rule['one'];
        if ($rule['one'] !== '' && preg_match($rule['re'], $suffix, $m) === 1) {
            $one = (string)preg_replace_callback('/\{([a-z])\}/', static function (array $x) use ($m): string { return (string)$m[$x[1]]; }, $one);
        }
        return substr(hash('sha256', $one), 0, 32);
    }

    /** @return array{v:int, h:string, day:int, until:int, sj:string, gone:bool}|null */
    private static function parse(string $line): ?array
    {
        $p = explode('|', $line);
        return count($p) === 6 ? ['v' => (int)$p[0], 'h' => $p[1], 'day' => (int)$p[2], 'until' => (int)$p[3], 'sj' => $p[4], 'gone' => $p[5] === 'gone'] : null;
    }

    private function line(string $entry): ?array { return self::parse((string)$this->kv->hGet($this->k(self::LEDGER), $entry)); }

    /** @return array<string,array> without the streams */
    private function ledger(): array
    {
        $out = [];
        foreach ((array)$this->kv->hGetAll($this->k(self::LEDGER)) as $entry => $line) {
            $l = self::parse((string)$line);
            if ($l !== null && strpos($l['h'], '-') !== 13) {
                $out[(string)$entry] = $l;
            }
        }
        return $out;
    }

    /** Something of it is here. Of a personal entry an empty one is nothing. */
    private function present(string $entry): bool
    {
        $v = $this->valueOf($entry);
        $r = $v === '' ? $this->rule($this->k(explode('|', $entry, 2)[0])) : null;
        return $v !== null && ($v !== '' || $r === null || !$r[1]['sealed']);
    }

    /** @return array<string,string> '' => a string's value, or a hash's fields; of a personal one only those that hold something */
    private function values(string $key, array $rule): array
    {
        if (!$this->kv->exists($key)) {
            return [];
        }
        $h = $this->hash($key) ?? ['' => (string)$this->kv->get($key)];
        return $rule['sealed'] ? array_filter($h, static function ($v): bool { return (string)$v !== ''; }) : $h;
    }

    /** Null when the key is no hash. */
    private function hash(string $key): ?array
    {
        try {
            $h = $this->kv->hGetAll($key);
        } catch (\Throwable $e) {
            return null;
        }
        return is_array($h) && $h !== [] ? $h : null;
    }

    /** @return string[]|null the fields of a hash STORE was told of or that are here; null for a string */
    private function fieldsOf(string $key, string $suffix): ?array
    {
        $h = $this->kv->exists($key) ? $this->hash($key) : null;
        return $h === null ? null : array_map('strval', array_keys($h));
    }

    private function left(string $key): int
    {
        try {
            return max(0, (int)$this->kv->ttl($key));
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** @return string[] every key a pattern stands for */
    private function expand(string $pattern): array
    {
        $out = [$pattern];
        if (!preg_match_all('/\{([a-z])\}/', $pattern, $m)) {
            return $out;
        }
        foreach (array_unique($m[1]) as $name) {
            $next = [];
            foreach ($out as $p) {
                foreach ($this->names($name) as $v) {
                    $next[] = str_replace('{' . $name . '}', $v, $p);
                }
            }
            $out = $next;
        }
        return $out;
    }

    /** @return string[] */
    private function names(string $part): array
    {
        $p = $this->parts[$part];
        if (is_array($p)) {
            return $p;
        }
        if (is_int($p)) {
            // a day to come as well: what is planned is kept too
            return array_map(static function (int $i): string { return (new \DateTimeImmutable("-{$i} days", new \DateTimeZone('Europe/Amsterdam')))->format('Y-m-d'); }, range(-$p, $p));
        }
        return array_values(array_unique(array_filter(array_map('strval', (array)$this->kv->hGetAll($this->k($p))), static function (string $v): bool { return preg_match('/\A[^:|]+\z/', $v) === 1; })));
    }

    /** @param array<string,true> $subjects their events leave this machine's stream as well */
    private function dropEvents(array $subjects): void
    {
        if ($subjects === []) {
            return;
        }
        $this->sweep(function (array $f) use ($subjects): bool {
            return isset($subjects[substr((string)($f['sj'] ?? ''), strlen($this->site) + 3)]);
        });
    }

    /** Waits until STORE has written all it was told; false when it lags, or does not read this stream at all. */
    public function read(int $seconds): bool
    {
        return $this->level(microtime(true) + $seconds);
    }

    /** Whether every reader has written what stands on the stream now. */
    private function level(float $until): bool
    {
        $last = (string)array_key_first((array)$this->kv->xRevRange($this->k(self::EVENTS), '+', '-', 1));
        do {
            try {
                $groups = (array)$this->kv->xInfo('GROUPS', $this->k(self::EVENTS));
            } catch (\Throwable $e) {
                $groups = [];  // no such stream yet
            }
            if ($last === '' && $groups === []) {
                return true;  // nothing was ever told
            }
            $behind = array_filter($groups, static function ($g) use ($last): bool {
                return (int)($g['pending'] ?? 1) !== 0 || ($last !== '' && self::before((string)($g['last-delivered-id'] ?? '0-0'), $last));
            });
            if ($groups !== [] && $behind === []) {
                return true;
            }
            usleep(50000);
        } while (microtime(true) < $until);
        return false;
    }

    /** What STORE has had for two weeks leaves this machine's stream. */
    private function tidy(): void
    {
        $seen = null;
        try {
            foreach ((array)$this->kv->xInfo('GROUPS', $this->k(self::EVENTS)) as $g) {
                $at = (string)($g['last-delivered-id'] ?? '0-0');
                $free = (int)($g['pending'] ?? 1) === 0 ? $at : '0-0';
                $seen = $seen === null || self::before($free, $seen) ? $free : $seen;
            }
        } catch (\Throwable $e) {
            return;
        }
        $cut = (time() - self::EVENTS_DAYS * self::DAY) * 1000 . '-0';
        if ($seen !== null) {
            $this->sweep(static function (array $f, string $at) use ($seen, $cut): bool { return self::before($at, $cut) && !self::before($seen, $at); }, $cut);
        }
    }

    private static function before(string $a, string $b): bool
    {
        [$x, $y] = [array_map('intval', explode('-', $a . '-0')), array_map('intval', explode('-', $b . '-0'))];
        return $x[0] === $y[0] ? $x[1] < $y[1] : $x[0] < $y[0];
    }

    private function sweep(callable $gone, string $end = '+'): void
    {
        $key = $this->k(self::EVENTS);
        for ($from = '-'; ($rows = (array)$this->kv->xRange($key, $from, $end, 500)) !== []; $from = '(' . array_key_last($rows)) {
            $ids = [];
            foreach ($rows as $at => $f) {
                if (is_array($f) && $gone($f, (string)$at)) {
                    $ids[] = (string)$at;
                }
            }
            if ($ids !== []) {
                $this->kv->xDel($key, $ids);
            }
        }
    }

    // ---- back again ----

    /**
     * What STORE kept, as it stood last: per entry its latest event that still counts, and per stream its entries in order.
     *
     * @param iterable $events rows of app.* as STORE gives them, sealed ones opened (`p` filled): {at, t, id, v, y, op, ex, sj, ts, p}
     * @return array{0:array<string,array>, 1:array<string,array<string,array>>, 2:int, 3:int} entries with `value` (null: unread), streams, how many are over, how many events
     */
    private static function latest(iterable $events, int $now): array
    {
        $last = $streams = [];
        $over = $seen = 0;
        foreach ($events as $e) {
            if (strncmp((string)($e['t'] ?? ''), 'app.', 4) !== 0 || ($e['id'] ?? '') === '' || !in_array($e['y'] ?? '', ['s', 'h', 'x'], true)) {
                continue;
            }
            $seen++;
            $id = (string)$e['id'];
            if ($e['y'] === 'x') {
                [$suffix, $at] = explode('|', $id, 2) + [1 => ''];
                $streams[$suffix][$at] = $e;
            } elseif (!isset($last[$id]) || !self::before((string)$e['at'], (string)$last[$id]['at'])) {
                $last[$id] = $e;
            }
        }
        foreach ($last as $id => $e) {
            if (($e['op'] ?? '') === 'gone' || ((int)($e['ex'] ?? 0) > 0 && (int)$e['ex'] <= $now)) {
                unset($last[$id]);
                $over++;
                continue;
            }
            $value = json_decode((string)($e['p'] ?? ''), true)['value'] ?? null;
            $last[$id]['value'] = is_string($value) ? $value : null;
        }
        ksort($last, SORT_STRING);
        foreach ($streams as $suffix => $rows) {
            uksort($rows, static function ($a, $b): int { return self::before((string)$a, (string)$b) ? -1 : 1; });
            $streams[$suffix] = $rows;
        }
        return [$last, $streams, $over, $seen];
    }

    /**
     * Holds STORE's copy against what is here, changing nothing.
     *
     * @return array{events:int, same:int, differ:string[], only_there:string[], only_here:string[], unread:int}
     */
    public function compare(iterable $events, ?int $now = null): array
    {
        [$last, $streams, , $seen] = self::latest($events, $now ?? time());
        $n = ['events' => $seen, 'same' => 0, 'differ' => [], 'only_there' => [], 'only_here' => [], 'unread' => 0];
        $here = [];
        foreach ($this->rules as $pattern => $rule) {
            foreach ($this->expand((string)$pattern) as $suffix) {
                if ($rule['stream']) {
                    foreach ((array)$this->kv->xRange($this->k($suffix), '-', '+') as $at => $fields) {
                        $there = json_decode((string)($streams[$suffix][$at]['p'] ?? ''), true)['value'] ?? null;
                        $there === null ? $n['only_here'][] = $suffix . '|' . $at : ($there == $fields ? $n['same']++ : $n['differ'][] = $suffix . '|' . $at);
                    }
                    continue;
                }
                foreach ($this->values($this->k($suffix), $rule) as $field => $value) {
                    $here[$field === '' ? $suffix : $suffix . '|' . $field] = (string)$value;
                }
            }
        }
        foreach ($last as $id => $e) {
            $value = $here[$id] ?? $this->valueOf((string)$id);
            unset($here[$id]);
            if ($value === null && ($e['value'] !== '' || empty($e['sj']))) {
                $n['only_there'][] = (string)$id;
            } elseif ($e['value'] === null) {
                $n['unread']++;
            } else {
                (string)$value === $e['value'] ? $n['same']++ : $n['differ'][] = (string)$id;
            }
        }
        $n['only_here'] = array_merge($n['only_here'], array_map('strval', array_keys($here)));
        return $n;
    }

    /**
     * Puts back what STORE kept. What is here stays as it is unless $over; what ended in the meantime stays away.
     *
     * @param object $kv the storage itself, not a Kept
     * @return array{put:int, here:int, over:int, unread:int}
     */
    public static function restore(object $kv, string $site, iterable $events, bool $over = false, ?int $now = null): array
    {
        $now = $now ?? time();
        $k = static function (string $suffix) use ($site): string { return '{' . $site . '}:' . $suffix; };
        [$last, $streams, $ended] = self::latest($events, $now);
        $n = ['put' => 0, 'here' => 0, 'over' => $ended, 'unread' => 0];
        $ends = [];
        foreach ($last as $id => $e) {
            [$suffix, $field] = array_pad(explode('|', (string)$id, 2), 2, null);
            $ex = (int)($e['ex'] ?? 0);
            $value = $e['value'];
            if ($value === null) {
                $n['unread']++;
                continue;
            }
            $was = $field === null ? $kv->get($k($suffix)) : $kv->hGet($k($suffix), $field);
            if (!$over && $was !== false && $was !== null) {
                $n['here']++;
                continue;
            }
            if ($field === null) {
                $ex > 0 ? $kv->setex($k($suffix), $ex - $now, $value) : $kv->set($k($suffix), $value);
            } else {
                $kv->hSet($k($suffix), $field, $value);
                $ends[$suffix] = max($ends[$suffix] ?? 0, $ex);
            }
            $subject = substr((string)($e['sj'] ?? ''), strlen($site) + 3);
            $kv->hSet($k(self::LEDGER), (string)$id, implode('|', [(int)$e['v'], self::mark($value), intdiv((int)$e['ts'], 1000 * self::DAY), $ex > 0 ? intdiv($ex, self::DAY) + 1 : 0, $subject, $value === '' && $subject !== '' ? 'gone' : '']));
            $n['put']++;
        }
        foreach ($ends as $suffix => $ex) {
            if ($ex > 0) {
                $kv->expire($k((string)$suffix), $ex - $now);
            }
        }
        foreach ($streams as $suffix => $rows) {
            $there = array_key_last((array)$kv->xRange($k((string)$suffix), '-', '+'));
            foreach ($rows as $at => $e) {
                $fields = json_decode((string)($e['p'] ?? ''), true)['value'] ?? null;
                if (!is_array($fields)) {
                    $n['unread']++;
                } elseif ($there !== null && !self::before((string)$there, (string)$at)) {
                    $n['here']++;
                } else {
                    $kv->xAdd($k((string)$suffix), (string)$at, array_map('strval', $fields));
                    $n['put']++;
                }
            }
            $kv->hSet($k(self::LEDGER), (string)$suffix, '1|' . array_key_last($rows) . '|' . intdiv($now, self::DAY) . '|0||');
        }
        return $n;
    }

    private function valueOf(string $entry): ?string
    {
        [$suffix, $field] = array_pad(explode('|', $entry, 2), 2, null);
        $v = $field === null ? $this->kv->get($this->k($suffix)) : $this->kv->hGet($this->k($suffix), $field);
        return $v === false || $v === null ? null : (string)$v;
    }
}
