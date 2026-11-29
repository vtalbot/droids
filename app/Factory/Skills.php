<?php

namespace App\Factory;

use App\Models\Droid;
use App\Models\Project;
use App\Models\Skill;
use App\Models\ToolRequest;
use App\Runs\Memory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What a droid can do beyond its role: skill files managers wrote for it, and
 * tools from an approved catalog. Every droid also gets the find-skill skill:
 * the library of skills it does not have yet and the tool catalog, and how to
 * ask its manager for one.
 */
class Skills
{
    /** Where skill files go in a run's working folder, kept out of git. */
    public const DIR = '.claude/skills';

    /** Folder prefix of the skills Droids places, so a repo's own skills stay apart. */
    public const PREFIX = 'droids-';

    public const FINDER = 'find-skill';

    /**
     * Tools a manager may grant on its own: key => [label, what it is for, Claude allowed-tools patterns].
     * Builds already run with every permission; these widen what reviews and conversations may do.
     *
     * @var array<string, array{0: string, 1: string, 2: string}>
     */
    public const CATALOG = [
        'web-search' => ['Web search', 'Search the web for docs, errors and releases.', 'WebSearch'],
        'web-fetch' => ['Web fetch', 'Read a web page, such as a library\'s docs or a changelog.', 'WebFetch'],
        'git-history' => ['Git history', 'Read history, blame and diffs.', 'Bash(git log:*),Bash(git diff:*),Bash(git show:*),Bash(git blame:*)'],
        'run-tests' => ['Run tests', 'Run the project\'s test suite to check a claim.', 'Bash(php artisan test:*),Bash(npm test:*),Bash(npm run test:*),Bash(pytest:*),Bash(go test:*),Bash(cargo test:*)'],
        'package-info' => ['Package info', 'Look up package versions and metadata.', 'Bash(npm view:*),Bash(composer show:*),Bash(pip show:*)'],
    ];

    /** Requests a droid may file per day, so a confused droid cannot flood its manager. */
    public const DAILY_REQUESTS = 3;

    public function __construct(private Memory $memory) {}

    /**
     * Skills the droid has: its own, its department's (company-wide or on its project), and its project's.
     *
     * @return Collection<int, Skill>
     */
    public function visible(Droid $droid, ?Project $project): Collection
    {
        $projectId = $project->id ?? $droid->project_id;

        return Skill::where(function (Builder $q) use ($droid, $projectId) {
            $q->where(fn (Builder $q) => $q->where('scope', 'droid')->where('droid_id', $droid->id));
            if ($droid->department) {
                $q->orWhere(fn (Builder $q) => $q->where('scope', 'department')->where('department', $droid->department)
                    ->where(fn (Builder $q) => $q->whereNull('project_id')->when($projectId, fn (Builder $q) => $q->orWhere('project_id', $projectId))));
            }
            if ($projectId) {
                $q->orWhere(fn (Builder $q) => $q->where('scope', 'project')->where('project_id', $projectId));
            }
        })->orderBy('name')->get()->unique('name')->values();
    }

    /**
     * Skills a droid could ask for: what other droids on its project, or in any
     * project when the skill names none, already use. Never another project's.
     *
     * @return Collection<int, Skill>
     */
    public function library(Droid $droid, ?Project $project): Collection
    {
        $projectId = $project->id ?? $droid->project_id;
        $have = $this->visible($droid, $project)->pluck('name')->all();

        return Skill::where(fn (Builder $q) => $q->whereNull('project_id')->when($projectId, fn (Builder $q) => $q->orWhere('project_id', $projectId)))
            ->whereNotIn('name', $have)->orderBy('name')->limit(40)->get()->unique('name')->values();
    }

    /**
     * The skill files to place in a run's working folder, the finder first.
     *
     * @return list<array{name: string, content: string}>
     */
    public function files(Droid $droid, ?Project $project): array
    {
        $files = [['name' => self::PREFIX.self::FINDER, 'content' => $this->finder($droid, $project)]];
        foreach ($this->visible($droid, $project) as $skill) {
            $files[] = ['name' => self::PREFIX.$skill->name, 'content' => self::render($skill->name, $skill->description, $skill->body)];
        }

        return $files;
    }

    /**
     * Prompt lines naming the skills, so an engine without skill support can still read them.
     *
     * @return list<string>
     */
    public function promptLines(Droid $droid, ?Project $project): array
    {
        $lines = ['', 'Your skills are in '.self::DIR.'/ (read a skill\'s SKILL.md when it fits the work):',
            '- '.self::PREFIX.self::FINDER.': find a skill or tool you lack, and ask your manager for it.'];
        foreach ($this->visible($droid, $project) as $skill) {
            $lines[] = '- '.self::PREFIX."{$skill->name}: {$skill->description}";
        }

        return $lines;
    }

    /**
     * The allowed-tools patterns a droid's granted tools add to its runs.
     *
     * @return list<string>
     */
    public static function allowedTools(Droid $droid): array
    {
        $out = [];
        foreach ($droid->tools ?? [] as $tool) {
            foreach (explode(',', self::CATALOG[$tool][2] ?? (string) $tool) as $pattern) {
                $pattern = trim($pattern);
                if (self::validPattern($pattern)) {
                    $out[] = $pattern;
                }
            }
        }

        return array_values(array_unique($out));
    }

    /** An allowed-tools pattern the CLI accepts, like WebFetch or Bash(npm view:*). */
    public static function validPattern(string $pattern): bool
    {
        return preg_match('/^[A-Za-z][\w-]*(\([^()\n]{1,120}\))?$/', $pattern) === 1;
    }

    /** Give a droid a catalog tool, or a pattern the person granted. */
    public function grant(Droid $droid, string $tool): bool
    {
        if (! isset(self::CATALOG[$tool]) && ! self::validPattern($tool)) {
            return false;
        }
        $tools = $droid->tools ?? [];
        if (! in_array($tool, $tools, true)) {
            $droid->update(['tools' => [...$tools, $tool]]);
        }

        return true;
    }

    /** The catalog key a manager's words name, if any. */
    public static function catalogKey(string $tool): ?string
    {
        $tool = Str::lower(trim($tool));
        foreach (self::CATALOG as $key => [$label]) {
            if ($tool === $key || $tool === Str::lower($label)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Write or update a skill a manager made for a droid, its department or its project.
     * Refused (null) outside the manager's reach, or when a skill for other projects names one.
     *
     * @param  array<mixed>  $spec  {name, description, body}
     */
    public function write(Droid $author, string $scope, array $spec, ?Droid $for = null, ?Project $project = null, ?int $problemId = null): ?Skill
    {
        $name = Str::slug(is_string($spec['name'] ?? null) ? $spec['name'] : '');
        $description = is_string($spec['description'] ?? null) ? Str::limit(trim($spec['description']), 280, '') : '';
        $body = is_string($spec['body'] ?? null) ? Str::limit(trim($spec['body']), 8000, '') : '';
        if ($name === '' || $name === self::FINDER || $description === '' || $body === '' || strlen($name) > 50) {
            return null;
        }
        $row = ['scope' => $scope, 'name' => $name];
        switch ($scope) {
            case 'droid':
                if (! $for) {
                    return null;
                }
                $row['droid_id'] = $for->id;
                $row['project_id'] = $for->project_id;
                break;
            case 'department':
                $department = $for->department ?? $author->department;
                if (! $department) {
                    return null;
                }
                $row['department'] = $department;
                // A Lead's department skill stays on its project; a Director's spans every project.
                $row['project_id'] = Hierarchy::isGlobal($author->level) ? null : ($project->id ?? $author->project_id);
                break;
            case 'project':
                if (! $project || ($author->project_id !== $project->id && ! Hierarchy::isGlobal($author->level))) {
                    return null;
                }
                $row['project_id'] = $project->id;
                break;
            default:
                return null;
        }
        if (($row['project_id'] ?? null) === null && $this->memory->namesAProject("{$description} {$body}")) {
            return null; // no bleed between projects
        }
        $skill = Skill::firstOrNew($row);
        $skill->fill(['description' => $description, 'body' => $body, 'author_id' => $author->id, 'problem_id' => $problemId ?? $skill->problem_id])->save();

        return $skill;
    }

    /** Ask the person for a tool the catalog does not have. */
    public function requestTool(Droid $manager, ?Droid $for, string $tool, string $reason, ?Project $project = null, ?int $problemId = null): ToolRequest
    {
        $tool = Str::limit(trim($tool), 120, '');
        $open = ToolRequest::where('status', 'open')->where('tool', $tool)->where('droid_id', $for?->id)->first();

        return $open ?? ToolRequest::create([
            'droid_id' => $for?->id,
            'requested_by_id' => $manager->id,
            'project_id' => $project->id ?? $for?->project_id,
            'problem_id' => $problemId,
            'tool' => $tool,
            'reason' => Str::limit(trim($reason), 1000, ''),
        ]);
    }

    /**
     * A request block a droid put in its answer or summary, if any:
     * ```request {"skill": "...", "tool": "...", "why": "..."} ```
     *
     * @return array{skill: string|null, tool: string|null, why: string}|null
     */
    public static function parseRequest(string $text): ?array
    {
        if (preg_match('/```request\s*(\{.*?\})\s*```/s', $text, $m) !== 1) {
            return null;
        }
        $data = json_decode($m[1], true);
        if (! is_array($data)) {
            return null;
        }
        $skill = is_string($data['skill'] ?? null) && trim($data['skill']) !== '' ? Str::limit(trim($data['skill']), 120, '') : null;
        $tool = is_string($data['tool'] ?? null) && trim($data['tool']) !== '' ? Str::limit(trim($data['tool']), 120, '') : null;
        $why = is_string($data['why'] ?? null) ? Str::limit(trim($data['why']), 1000, '') : '';
        if (! $skill && ! $tool) {
            return null;
        }

        return ['skill' => $skill, 'tool' => $tool, 'why' => $why];
    }

    /** The finder skill: what the droid could ask for, and how. */
    private function finder(Droid $droid, ?Project $project): string
    {
        $have = $droid->tools ?? [];
        $library = $this->library($droid, $project)->map(fn (Skill $s) => "- {$s->name}: {$s->description}")->all();
        $tools = collect(self::CATALOG)->reject(fn ($t, string $key) => in_array($key, $have, true))
            ->map(fn (array $t, string $key) => "- {$key}: {$t[1]}")->values()->all();

        return self::render(self::FINDER, 'Use when you lack a skill or a tool to finish your work well: find it in the library or the tool catalog and ask your manager for it.', implode("\n", [
            '# Find a skill or a tool',
            '',
            'When the work needs know-how or a tool you do not have, do not guess and do not stop. Look below first.',
            '',
            '## Skills other droids use',
            '',
            ...($library ?: ['- None yet.']),
            '',
            '## Tools in the catalog',
            '',
            ...($tools ?: ['- You have every catalog tool.']),
            '',
            '## Asking for one',
            '',
            'Finish what you can, then end your final answer or summary with one block:',
            '',
            '```request',
            '{"skill": "name from the library, or a short description of a new one", "tool": "catalog key, or the tool you need", "why": "what it would have let you do"}',
            '```',
            '',
            'Leave out "skill" or "tool" when you only need the other. Your manager takes it to the daily meeting and grants it, writes the skill, or asks the person for a tool that is not in the catalog. Ask only for what the work needs.',
        ]));
    }

    private static function render(string $name, string $description, string $body): string
    {
        $description = str_replace(["\n", '"'], [' ', "'"], $description);

        return "---\nname: ".self::PREFIX."{$name}\ndescription: \"{$description}\"\n---\n\n{$body}\n";
    }
}
