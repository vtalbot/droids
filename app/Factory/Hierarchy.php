<?php

namespace App\Factory;

use App\Models\Droid;
use App\Models\Project;
use Illuminate\Support\Collection;

/**
 * The droids' chain of command. Each droid sits at a level in a department;
 * its manager is not stored but found: the nearest filled seat above it, so
 * an empty seat is skipped and a small crew still has someone to hand up to.
 */
class Hierarchy
{
    public const EXECUTOR = 0;

    public const LEAD = 1;

    public const PRODUCT_OWNER = 2;

    public const PRODUCER = 3;

    public const DIRECTOR = 4;

    public const CEO = 5;

    /** @var array<int, string> */
    public const LEVELS = [
        self::EXECUTOR => 'Executor',
        self::LEAD => 'Lead',
        self::PRODUCT_OWNER => 'Product Owner',
        self::PRODUCER => 'Producer',
        self::DIRECTOR => 'Director',
        self::CEO => 'CEO',
    ];

    public const DEPARTMENTS = ['engineering', 'design', 'qa', 'product'];

    /**
     * The seat each role takes: [level, department]. A null level is staff
     * (HR, Triager, Mechanic): they serve the hierarchy and never decide for it.
     *
     * @var array<string, array{0: int|null, 1: string|null}>
     */
    public const SEATS = [
        'Builder' => [self::EXECUTOR, 'engineering'],
        'Fixer' => [self::EXECUTOR, 'engineering'],
        'Docs' => [self::EXECUTOR, 'engineering'],
        'Tester' => [self::EXECUTOR, 'qa'],
        'Reviewer' => [self::EXECUTOR, 'qa'],
        'Copywriter' => [self::EXECUTOR, 'design'],
        'Tech Lead' => [self::LEAD, 'engineering'],
        'QA Lead' => [self::LEAD, 'qa'],
        'Designer' => [self::LEAD, 'design'],
        'Planner' => [self::PRODUCT_OWNER, 'product'],
        'Orchestrator' => [self::PRODUCER, null],
        'Director' => [self::DIRECTOR, 'engineering'],
        'CEO' => [self::CEO, null],
        'Triager' => [null, 'product'],
        'Mechanic' => [null, null],
        'HR' => [null, null],
    ];

    /** Levels whose seats span every project: a Director or the CEO is on no project. */
    public static function isGlobal(?int $level): bool
    {
        return $level !== null && $level >= self::DIRECTOR;
    }

    /** @return array{0: int|null, 1: string|null} */
    public static function seatFor(string $role): array
    {
        return self::SEATS[$role] ?? [self::EXECUTOR, null];
    }

    public static function levelName(?int $level): string
    {
        return $level === null ? 'Staff' : (self::LEVELS[$level] ?? 'Executor');
    }

    /**
     * The droid's manager: the nearest filled seat above it, on its project for
     * Lead, Product Owner and Producer, in its department for a Lead or a
     * Director. Staff answer to the Producer (the Triager to the Product Owner). Null for the CEO, or when every
     * seat above is empty.
     *
     * @param  string|null  $department  the department the work belongs to, when it is not the droid's own
     *                                   (a Producer handing up a builder's problem goes to the engineering Director)
     */
    public function manager(Droid $droid, ?Project $project = null, ?string $department = null): ?Droid
    {
        $projectId = $project->id ?? $droid->project_id;
        $department ??= $droid->department;
        $from = $droid->level === null ? ($droid->department === 'product' ? self::PRODUCT_OWNER : self::PRODUCER) : $droid->level + 1;
        for ($level = $from; $level <= self::CEO; $level++) {
            if ($seat = $this->seat($level, $department, $projectId, $droid)) {
                return $seat;
            }
        }

        return null;
    }

    /** One line for a droid's prompt: its seat and who it reports to. */
    public function seatLine(Droid $droid, ?Project $project = null): string
    {
        $seat = self::levelName($droid->level).($droid->department ? " ({$droid->department})" : '');
        $manager = $this->manager($droid, $project);

        return "Your seat in the droid hierarchy: {$seat}. ".($manager
            ? "You report to {$manager->unit} {$manager->name}, the ".self::levelName($manager->level).'.'
            : 'Nobody sits above you.');
    }

    /**
     * Everyone above the droid, nearest first, up to the CEO, staying in the
     * droid's department for Leads and Directors.
     *
     * @return list<Droid>
     */
    public function chain(Droid $droid, ?Project $project = null): array
    {
        $out = [];
        $seen = [$droid->id => true];
        $current = $droid;
        // The work keeps its department all the way up.
        while (($next = $this->manager($current, $project, $droid->department)) && ! isset($seen[$next->id])) {
            $out[] = $next;
            $seen[$next->id] = true;
            $current = $next;
        }

        return $out;
    }

    /**
     * The droids in each seat, top down: the CEO and Directors, then each
     * project's Producer, Product Owner, Leads and executors, then staff.
     *
     * @return Collection<int, Droid>
     */
    public function orgChart(): Collection
    {
        return Droid::orderByRaw('level is null')->orderByDesc('level')->orderBy('department')->orderBy('unit')->get();
    }

    private function seat(int $level, ?string $department, ?int $projectId, Droid $except): ?Droid
    {
        $query = Droid::where('level', $level)->where('temporary', false)->whereKeyNot($except->id)->orderBy('unit');
        if (self::isGlobal($level)) {
            $query->whereNull('project_id');
        } elseif ($projectId === null) {
            return null; // Leads, Product Owners and Producers work on one project
        } else {
            $query->where('project_id', $projectId);
        }
        if ($level === self::LEAD || $level === self::DIRECTOR) {
            if ($department === null) {
                return null;
            }
            $query->where('department', $department);
        }

        return $query->first();
    }
}
