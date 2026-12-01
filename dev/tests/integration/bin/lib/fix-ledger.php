<?php
/**
 * Fix ledger: which upstream commit made a failing test pass, so the
 * report can credit whoever fixed it.
 *
 * Kept as <baseline-repo>/fixes.json and folded forward one run at a time
 * (generate-report adds each new run). Without a ledger file it rebuilds
 * itself from the baseline repo's git history, which holds every run.
 *
 * A fix is a test that failed in at least two runs and then passed on a
 * later commit. One failing run is not enough: a flaky test that fails
 * once would otherwise get the next commit credited for "fixing" it. A
 * fix stays pending until the test's next run: passing again confirms it,
 * failing again revokes it as a flake. A pass on the same commit that
 * failed is a flake too and resets the count. Skipped tests and failures
 * diagnosed job-incomplete (the job never ran; infrastructure, not the
 * test) carry no information either way and are ignored.
 *
 * Attribution: the fix landed somewhere in (last failing commit, first
 * passing commit] on main's first-parent line. Commits that cannot have
 * changed the outcome are dropped first: ones touching only other test
 * classes, other test suites (unit, static, functional) or docs. If one
 * commit is left it is that one. Otherwise the first rule that singles
 * out one commit wins: it changed the test file; it changed the module's
 * integration tests; it changed the integration test framework; it
 * changed the module's code. A rule that matches several commits narrows
 * the candidates to those, and the fix is listed as "one of these" rather
 * than guessed. bin/bisect-fixes later settles those by re-running the
 * test on commits inside the range, and records the result here.
 */
final class FixLedger
{
    /** Methods whose attribution is exact rather than a heuristic. */
    public const CERTAIN = [
        'only-commit' => true, 'only-candidate' => true, 'touched-test' => true, 'bisected' => true,
    ];

    /** Bump to rebuild existing ledgers from history (2: failure diagnosis). */
    private const SCHEMA = 2;

    private const BAD = ['fail' => true, 'error' => true];

    private array $data;

    /** @var array<string, list<string>|null> range => first-parent shas */
    private array $ranges = [];

    /** @var array<string, list<string>> sha => changed paths */
    private array $files = [];

    public function __construct(private string $file, private string $repo)
    {
        $this->data = json_decode((string) @file_get_contents($file), true) ?: [];
        if (($this->data['schema'] ?? 0) !== self::SCHEMA) {
            $this->data = [];
        }
        $this->data += ['schema' => self::SCHEMA, 'runs' => [], 'tests' => [], 'fixes' => [], 'commits' => []];
    }

    /** False when there is no ledger yet, or it predates the current schema. */
    public function exists(): bool
    {
        return (bool) $this->data['runs'];
    }

    /**
     * Rebuild from every run in the baseline repo's history, oldest first.
     * Early runs rewrote <sha>.json in place, so a run is a (commit, file)
     * pair, not a file name.
     */
    public function backfill(string $baselineRepo): void
    {
        $git = 'git -C ' . escapeshellarg($baselineRepo);
        $log = (string) shell_exec(
            "$git log --reverse --format=C%H --name-status --diff-filter=AM -- baselines 2>/dev/null"
        );
        $commit = null;
        foreach (explode("\n", $log) as $line) {
            if (str_starts_with($line, 'C')) {
                $commit = substr($line, 1);
                continue;
            }
            if (!$commit || !preg_match('/^[AM]\s+(baselines\/(\S+)\.json)$/', $line, $m)) {
                continue;
            }
            $run = json_decode(
                (string) shell_exec("$git show " . escapeshellarg("$commit:{$m[1]}") . ' 2>/dev/null'),
                true
            );
            if (!isset($run['sha'], $run['tests'])) {
                continue;
            }
            // Timestamped names are unique run ids; legacy <sha>.json ones
            // need the commit to tell their re-runs apart.
            $id = preg_match('/-\d{14}$/', $m[2]) ? $m[2] : $m[2] . '@' . substr($commit, 0, 12);
            $this->add($id, $run);
        }
    }

    /** Fold one run into the ledger. Runs must arrive in chronological order. */
    public function add(string $runId, array $run): void
    {
        if (isset($this->data['runs'][$runId])) {
            return;
        }
        $this->data['runs'][$runId] = $run['date'] ?? '';
        $sha = $run['sha'];
        foreach ($run['tests'] as $id => $t) {
            if ($t['s'] === 'skip' || ($t['d'] ?? null) === 'job-incomplete') {
                continue;
            }
            $st = $this->data['tests'][$id] ?? [];
            if (isset($st['fix'])) {
                // The run after a fix decides whether it holds.
                $this->data['fixes'][$st['fix']]['status'] = isset(self::BAD[$t['s']]) ? 'revoked' : 'confirmed';
                $st = [];
            }
            if (isset(self::BAD[$t['s']])) {
                $st = ['n' => ($st['n'] ?? 0) + 1, 'sha' => $sha, 'run' => $runId, 'd' => $t['d'] ?? null];
            } elseif (($st['n'] ?? 0) >= 2 && $st['sha'] !== $sha) {
                $key = "$id@$runId";
                $this->data['fixes'][$key] = [
                    'test' => $id,
                    'from' => $st['sha'],
                    'sha' => $sha,
                    'run' => $runId,
                    'date' => $run['date'] ?? '',
                    'status' => 'pending',
                    // How the last failure was diagnosed: a deterministic one
                    // reproduces with the test alone, which is what bisecting needs.
                    'diag' => $st['d'] ?? null,
                ] + $this->attribute($id, $st['sha'], $sha);
                $st = ['fix' => $key];
            } else {
                $st = [];
            }
            if ($st) {
                $this->data['tests'][$id] = $st;
            } else {
                unset($this->data['tests'][$id]);
            }
        }
    }

    public function save(): void
    {
        file_put_contents(
            $this->file,
            json_encode($this->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"
        );
    }

    /** @return array<string, array> key "<test>@<run>" => fix, oldest first */
    public function fixes(): array
    {
        return $this->data['fixes'];
    }

    /**
     * Record what bisecting a fix found. $result['commit'] names the first
     * passing commit when it was found; otherwise the result says why not
     * and the attribution stays as it was.
     *
     * @param array{result: string, commit?: string, tested?: array<string, string>} $result
     */
    public function setBisect(string $key, array $result): void
    {
        $fx = &$this->data['fixes'][$key];
        $fx['bisect'] = $result;
        if (isset($result['commit'])) {
            $this->describe($result['commit']);
            $fx['method'] = 'bisected';
            $fx['commits'] = [$result['commit']];
        } elseif (isset($result['candidates'])) {
            $fx['commits'] = $result['candidates'];
        }
    }

    /** @return array{author: string, subject: string, pr: ?int, date: string}|null */
    public function commit(string $sha): ?array
    {
        return $this->data['commits'][$sha] ?? null;
    }

    /** @return array{method: string, commits: list<string>} */
    private function attribute(string $id, string $from, string $to): array
    {
        $commits = $this->range($from, $to);
        if (!$commits) {
            return ['method' => 'unknown', 'commits' => []];
        }
        if (count($commits) === 1) {
            return ['method' => 'only-commit', 'commits' => $commits];
        }
        $parts = explode('.', explode('::', $id)[0]);
        $testFile = 'dev/tests/integration/testsuite/' . implode('/', $parts) . '.php';
        $inert = fn (string $f): bool => $f !== $testFile && (
            str_ends_with($f, 'Test.php')
            || str_contains($f, '/Test/Unit/')
            || (bool) preg_match('~^dev/tests/(?!integration/)|\.(md|txt)$~i', $f)
        );
        $possible = array_values(array_filter(
            $commits,
            fn (string $c): bool => !$this->changed($c) || array_filter($this->changed($c), fn ($f) => !$inert($f))
        ));
        if (count($possible) === 1) {
            return ['method' => 'only-candidate', 'commits' => $possible];
        }
        $commits = $possible ?: $commits;
        $module = $parts[1] ?? '';
        $source = $module === 'Framework'
            ? 'lib/internal/Magento/Framework/' . ($parts[2] ?? '') . '/'
            : "app/code/Magento/$module/";
        $rules = [
            'touched-test' => fn (string $f): bool => $f === $testFile,
            'touched-module-tests' => fn (string $f): bool
                => str_starts_with($f, "dev/tests/integration/testsuite/Magento/$module/"),
            'touched-test-framework' => fn (string $f): bool
                => str_starts_with($f, 'dev/tests/integration/framework/'),
            'touched-module' => fn (string $f): bool => str_starts_with($f, $source),
        ];
        foreach ($rules as $method => $match) {
            $hits = array_values(array_filter(
                $commits,
                fn (string $c): bool => (bool) array_filter($this->changed($c), $match)
            ));
            if (count($hits) === 1) {
                return ['method' => $method, 'commits' => $hits];
            }
            if ($hits) {
                return ['method' => 'ambiguous', 'commits' => $hits];
            }
        }
        return ['method' => 'ambiguous', 'commits' => $commits];
    }

    /** First-parent commits in (from, to], oldest first; null if not a range on main. */
    public function range(string $from, string $to): ?array
    {
        $key = "$from..$to";
        if (!array_key_exists($key, $this->ranges)) {
            $out = $this->git('rev-list --first-parent --reverse ' . escapeshellarg($key));
            $ancestor = $this->git('merge-base --is-ancestor ' . escapeshellarg($from) . ' '
                . escapeshellarg($to) . ' && echo yes');
            $this->ranges[$key] = trim($ancestor) === 'yes' ? array_values(array_filter(explode("\n", $out))) : null;
            foreach ($this->ranges[$key] ?? [] as $c) {
                $this->describe($c);
            }
        }
        return $this->ranges[$key];
    }

    private function describe(string $sha): void
    {
        if (isset($this->data['commits'][$sha])) {
            return;
        }
        [$author, $subject, $date, $parents, $body] = explode(
            "\0",
            $this->git('show -s --format=%an%x00%s%x00%cI%x00%P%x00%b ' . escapeshellarg($sha))
        ) + ['', '', '', '', ''];
        // Squash merges end in "(#123)"; true merges say "Merge pull request #123".
        $pr = preg_match('/\(#(\d+)\)\s*$|^Merge pull request #(\d+)/', $subject, $m) ? (int) ($m[1] ?: $m[2]) : null;
        if (str_contains(trim($parents), ' ')) {
            // A merge's author is whoever pressed the button; the fix is the
            // merged branch's, and GitHub puts the PR title in the body.
            $author = trim($this->git('show -s --format=%an ' . escapeshellarg("$sha^2"))) ?: $author;
            if (str_starts_with($subject, 'Merge pull request')) {
                $subject = trim(strtok($body, "\n") ?: '') ?: $subject;
            }
        }
        $this->data['commits'][$sha] = [
            'author' => $author, 'subject' => $subject, 'pr' => $pr, 'date' => trim($date),
        ];
    }

    /** @return list<string> */
    private function changed(string $sha): array
    {
        // Against the first parent, so a merge commit lists what it brought in.
        return $this->files[$sha] ??= array_values(array_filter(explode(
            "\n",
            $this->git('diff --name-only ' . escapeshellarg("$sha^1") . ' ' . escapeshellarg($sha))
        )));
    }

    private function git(string $args): string
    {
        return (string) shell_exec('git -C ' . escapeshellarg($this->repo) . " $args 2>/dev/null");
    }
}
