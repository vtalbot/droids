<?php

namespace App\Runs;

use App\Factory\Hierarchy;
use App\Models\Droid;
use App\Models\MemoryEntry;
use App\Models\Project;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * A project's shared memory: notes the droids on it keep for each other
 * (conventions, commands, gotchas, decisions), as one Markdown document.
 *
 * The worker puts it in every run's clone at FILE. Runs that may write
 * (builds, fixes, designs) edit the file and the worker sends it back; runs
 * that answer in JSON add facts with a "remember" list instead.
 *
 * Beside that document, the hierarchy keeps scoped facts (MemoryEntry): for one
 * project, one department, one level or one droid. A droid only reads facts at
 * its level or below, and a project's facts only reach droids on that project,
 * so nothing bleeds from one project into another.
 */
class Memory
{
    public const FILE = '.droids/memory.md';

    /** Largest memory kept, in bytes. */
    public const MAX_BYTES = 50_000;

    public const HEADER = "# Shared memory\n\nNotes the droids on this project keep for each other.\n";

    /** The document a run starts from, or null when the run has no project. */
    public function content(?Project $project): ?string
    {
        if (! $project) {
            return null;
        }

        return $project->memory ?: self::HEADER;
    }

    /**
     * Lines for a droid's prompt that point it at the shared memory.
     *
     * @return list<string>
     */
    public function promptLines(?Project $project, bool $writable, ?Droid $droid = null): array
    {
        $scoped = $droid ? $this->scopedLines($droid, $project) : [];
        if (! $project) {
            return $scoped;
        }
        $empty = trim((string) $project->memory) === '';

        return ['',
            'Shared memory: '.self::FILE.' holds notes the droids on this project keep for each other: conventions, commands that work, gotchas, and what the person decided.'
            .($empty ? ' It is empty so far.' : ' Read it before you start.'),
            $writable
                ? 'When you learn something the next droid should know, add a short bullet to that file, with today\'s date. Only lasting facts: do not log what you did, and keep it short. It is not part of the repository: never commit it.'
                : 'To add to it, put what the next droid on this project should know in a "remember" list in your JSON answer, as short sentences that make sense on their own: facts about the code, and what the person decided or told you here (priorities, scope, plans agreed, preferences, things to avoid). Leave out what is already in it, and leave the list empty when nothing new came up.',
            ...$scoped,
        ];
    }

    /** Most scoped facts put in one prompt, newest first. */
    public const MAX_SCOPED = 40;

    /**
     * The scoped facts a droid may read while working on $project: its own, its
     * level's and its department's at or below its level, and the project's
     * when it is on that project (Directors and the CEO read the project they
     * work for).
     *
     * @return Collection<int, MemoryEntry>
     */
    public function visible(Droid $droid, ?Project $project): Collection
    {
        $level = $droid->level ?? Hierarchy::EXECUTOR;
        $onProject = $project && ($droid->project_id === $project->id || Hierarchy::isGlobal($droid->level));

        return MemoryEntry::where('level', '<=', $level)
            ->where(function (Builder $q) use ($droid, $project, $onProject) {
                $q->where(fn (Builder $q) => $q->where('scope', 'droid')->where('droid_id', $droid->id))
                    ->orWhere('scope', 'level');
                if ($droid->department) {
                    $q->orWhere(fn (Builder $q) => $q->where('scope', 'department')->where('department', $droid->department));
                }
                if ($onProject) {
                    $q->orWhere(fn (Builder $q) => $q->where('scope', 'project')->where('project_id', $project->id));
                }
            })
            ->latest('id')->limit(self::MAX_SCOPED)->get();
    }

    /** @return list<string> */
    private function scopedLines(Droid $droid, ?Project $project): array
    {
        $entries = $this->visible($droid, $project);
        if ($entries->isEmpty()) {
            return [];
        }
        $labels = ['droid' => 'your own notes', 'level' => 'for your level', 'department' => "for the {$droid->department} department", 'project' => 'for this project'];

        return ['', 'What the hierarchy has learned (follow these):',
            ...$entries->sortBy('id')->map(fn (MemoryEntry $e) => "- {$e->text} ({$labels[$e->scope]})")->values()->all()];
    }

    /**
     * Keep a scoped fact a droid wrote. Refused (null) when the droid writes above
     * its own level, in a scope it does not belong to, or names a project in a
     * fact meant for other projects.
     */
    public function write(Droid $author, string $scope, string $text, ?Project $project = null, ?int $level = null): ?MemoryEntry
    {
        $text = Str::limit(trim(preg_replace('/\s+/', ' ', $text) ?? ''), 300, '');
        $own = $author->level ?? Hierarchy::EXECUTOR;
        $level ??= $own;
        if ($text === '' || ! in_array($scope, MemoryEntry::SCOPES, true) || $level < 0 || $level > $own) {
            return null;
        }
        $row = ['scope' => $scope, 'level' => $level, 'text' => $text];
        switch ($scope) {
            case 'project':
                if (! $project || ($author->project_id !== $project->id && ! Hierarchy::isGlobal($author->level))) {
                    return null;
                }
                $row['project_id'] = $project->id;
                break;
            case 'department':
                if (! $author->department || $this->namesAProject($text)) {
                    return null;
                }
                $row['department'] = $author->department;
                break;
            case 'level':
                if ($this->namesAProject($text)) {
                    return null;
                }
                break;
            default:
                $row['droid_id'] = $author->id;
        }
        if (MemoryEntry::where(array_diff_key($row, ['text' => 1]))->whereRaw('lower(text) = ?', [Str::lower($text)])->exists()) {
            return null;
        }

        return MemoryEntry::create([...$row, 'author_id' => $author->id]);
    }

    /** Whether a fact names any project, its repository or its domain. */
    private function namesAProject(string $text): bool
    {
        $text = Str::lower($text);
        foreach (Project::all(['name', 'slug', 'repo', 'domain']) as $p) {
            $words = array_filter([$p->name, $p->slug, $p->repo, Str::after($p->repo, '/'), $p->domain], fn ($w) => is_string($w) && mb_strlen($w) >= 3);
            foreach ($words as $w) {
                if (preg_match('/(?<![\w-])'.preg_quote(Str::lower($w), '/').'(?![\w-])/u', $text) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Save the file a run sent back. Edits made by another run in the meantime are kept, and this run's new lines added to them. */
    public function save(Project $project, Droid $droid, string $base, string $edited): bool
    {
        $edited = $this->clip($edited);
        $current = $this->content($project);
        if ($edited === $base || $edited === $current) {
            return false;
        }

        if ($current === $base) {
            $next = $edited;
        } else {
            $old = array_flip(explode("\n", $base));
            $added = array_filter(explode("\n", $edited), fn (string $l) => trim($l) !== '' && ! isset($old[$l]) && ! str_contains((string) $current, $l));
            if ($added === []) {
                return false;
            }
            $next = rtrim((string) $current)."\n".implode("\n", $added)."\n";
        }

        $this->store($project, $droid, $next);

        return true;
    }

    /**
     * Append facts a droid listed in its JSON answer.
     *
     * @param  list<string>  $facts
     * @return list<string> the facts added
     */
    public function remember(Project $project, Droid $droid, array $facts): array
    {
        $lines = [];
        $added = [];
        $current = (string) $this->content($project);
        foreach (array_slice($facts, 0, 8) as $fact) {
            $fact = Str::limit(trim(preg_replace('/\s+/', ' ', $fact) ?? ''), 300);
            if ($fact !== '' && ! str_contains($current, $fact) && ! in_array($fact, $added, true)) {
                $lines[] = "- {$fact} ({$droid->unit} {$droid->name}, ".now()->toDateString().')';
                $added[] = $fact;
            }
        }
        if ($lines === []) {
            return [];
        }

        $this->store($project, $droid, rtrim($current)."\n".implode("\n", $lines)."\n");

        return $added;
    }

    /**
     * The facts in a decoded JSON answer.
     *
     * @return list<string>
     */
    public static function facts(mixed $list): array
    {
        $out = [];
        foreach (is_array($list) ? $list : [] as $f) {
            if (is_string($f) && trim($f) !== '') {
                $out[] = $f;
            }
        }

        return $out;
    }

    private function store(Project $project, Droid $droid, string $memory): void
    {
        $project->forceFill([
            'memory' => $this->clip($memory),
            'memory_droid_id' => $droid->id,
            'memory_updated_at' => now(),
        ])->save();
    }

    /** Keep the newest end of a memory that grew past the limit, under its header. */
    private function clip(string $memory): string
    {
        if (strlen($memory) <= self::MAX_BYTES) {
            return $memory;
        }

        return self::HEADER."\n".substr($memory, -(self::MAX_BYTES - strlen(self::HEADER) - 1));
    }
}
