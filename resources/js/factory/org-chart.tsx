import { Badge } from '@/components/ui/badge';
import type { Store } from '@/factory/app';
import { LEVELS, type Droid } from '@/factory/data';
import { DroidAvatar } from '@/factory/droid-avatar';

/** Seats every project should have filled, top down; empty ones are skipped when droids hand work up. */
const SEATS: { level: number; label: string; global?: boolean }[] = [
    { level: 5, label: LEVELS[5], global: true },
    { level: 4, label: 'Directors', global: true },
    { level: 3, label: LEVELS[3] },
    { level: 2, label: LEVELS[2] },
    { level: 1, label: 'Leads' },
    { level: 0, label: 'Executors' },
];

/** The droid hierarchy, one row per level, for one project or all of them. */
export function OrgChart({
    store,
    project,
}: {
    store: Store;
    project: string;
}) {
    const inScope = (d: Droid, global?: boolean) =>
        global || project === 'all' || d.project === project;
    const name = (slug?: string | null) => {
        const d = store.droids.find((x) => x.id === slug);
        return d ? `${d.unit} ${d.name}` : null;
    };
    const staff = store.droids.filter((d) => d.level == null && inScope(d));
    return (
        <div className="mb-6 rounded-xl border">
            <div className="border-b px-4 py-3">
                <div className="font-medium">Hierarchy</div>
                <p className="text-sm text-muted-foreground">
                    A stuck droid hands its card to the nearest filled seat
                    above it. Empty seats are skipped.
                </p>
            </div>
            <div className="divide-y">
                {SEATS.map((seat) => {
                    const droids = store.droids.filter(
                        (d) =>
                            d.level === seat.level && inScope(d, seat.global),
                    );
                    return (
                        <div
                            key={seat.level}
                            className="flex flex-wrap items-center gap-2 px-4 py-2.5"
                        >
                            <div className="w-32 shrink-0 text-xs font-medium tracking-wide text-muted-foreground uppercase">
                                {seat.label}
                            </div>
                            {droids.length === 0 ? (
                                <span className="text-sm text-muted-foreground italic">
                                    Empty
                                </span>
                            ) : (
                                droids.map((d) => (
                                    <Seat
                                        key={d.id}
                                        d={d}
                                        manager={name(d.manager)}
                                        showProject={
                                            project === 'all' && !seat.global
                                        }
                                    />
                                ))
                            )}
                        </div>
                    );
                })}
                {staff.length > 0 && (
                    <div className="flex flex-wrap items-center gap-2 px-4 py-2.5">
                        <div className="w-32 shrink-0 text-xs font-medium tracking-wide text-muted-foreground uppercase">
                            Staff
                        </div>
                        {staff.map((d) => (
                            <Seat
                                key={d.id}
                                d={d}
                                manager={name(d.manager)}
                                showProject={project === 'all'}
                            />
                        ))}
                    </div>
                )}
            </div>
        </div>
    );
}

function Seat({
    d,
    manager,
    showProject,
}: {
    d: Droid;
    manager: string | null;
    showProject: boolean;
}) {
    return (
        <span
            className="inline-flex items-center gap-2 rounded-full border py-0.5 pr-2.5 pl-0.5 text-sm"
            title={manager ? `Reports to ${manager}` : 'Reports to nobody'}
        >
            <DroidAvatar
                provider={d.provider}
                status={d.status}
                seed={d.seed}
                className="size-6"
            />
            <span>
                {d.name}
                <span className="text-muted-foreground"> · {d.role}</span>
            </span>
            {d.department && (
                <Badge variant="outline" className="text-[10px]">
                    {d.department}
                </Badge>
            )}
            {showProject && d.project && (
                <span className="text-xs text-muted-foreground">
                    {d.project}
                </span>
            )}
        </span>
    );
}
