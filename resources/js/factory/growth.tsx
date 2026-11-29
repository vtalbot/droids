import { useState } from 'react';
import { CheckIcon, WrenchIcon, XIcon } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useSave } from '@/factory/api';
import type { Store } from '@/factory/app';
import type { Meeting, Skill, ToolRequest } from '@/factory/data';

const droidName = (store: Store, slug?: string | null) => {
    const d = store.droids.find((x) => x.id === slug);
    return d ? `${d.unit} ${d.name}` : null;
};

/** Tools managers asked for that the catalog does not have: the person grants or dismisses them. */
export function ToolRequests({
    store,
    project,
}: {
    store: Store;
    project: string;
}) {
    const requests = (store.toolRequests ?? []).filter(
        (r) => project === 'all' || !r.project || r.project === project,
    );
    if (requests.length === 0) return null;
    const open = requests.filter((r) => r.status === 'open').length;
    return (
        <div className="mb-6 rounded-xl border">
            <div className="border-b px-4 py-3">
                <div className="flex items-center gap-2 font-medium">
                    <WrenchIcon className="size-4" />
                    Tool requests
                    {open > 0 && <Badge variant="secondary">{open} open</Badge>}
                </div>
                <p className="text-sm text-muted-foreground">
                    Managers grant catalog tools on their own in their daily
                    meeting. These are tools the catalog does not have: grant
                    one with the allowed-tools pattern it needs, like WebFetch
                    or Bash(psql:*), once it is available on your workers.
                </p>
            </div>
            <ul className="divide-y">
                {requests.map((r) => (
                    <ToolRequestRow key={r.id} store={store} r={r} />
                ))}
            </ul>
        </div>
    );
}

function ToolRequestRow({ store, r }: { store: Store; r: ToolRequest }) {
    const save = useSave();
    const [grant, setGrant] = useState('');
    const [busy, setBusy] = useState(false);
    const act = async (action: 'grant' | 'dismiss') => {
        setBusy(true);
        await save(
            'POST',
            `/factory/tool-requests/${r.id}/${action}`,
            action === 'grant' ? { grant } : undefined,
        );
        setBusy(false);
    };
    const who = droidName(store, r.droid);
    const by = droidName(store, r.by);
    return (
        <li className="grid gap-2 px-4 py-3 text-sm">
            <div className="flex flex-wrap items-center gap-2">
                <span className="font-medium">{r.tool}</span>
                {who && (
                    <span className="text-muted-foreground">for {who}</span>
                )}
                {r.status !== 'open' && (
                    <Badge variant="outline" className="text-[10px]">
                        {r.status}
                        {r.grant ? `: ${r.grant}` : ''}
                    </Badge>
                )}
            </div>
            <div className="text-muted-foreground">{r.reason}</div>
            <div className="text-xs text-muted-foreground">
                {by && `Asked by ${by}`}
                {r.when && ` ${r.when}`}
            </div>
            {r.status === 'open' && (
                <div className="flex flex-wrap items-center gap-2">
                    <Input
                        aria-label="Allowed-tools pattern"
                        placeholder="Allowed-tools pattern (optional)"
                        value={grant}
                        onChange={(e) => setGrant(e.target.value)}
                        className="h-8 max-w-xs"
                    />
                    <Button
                        size="sm"
                        disabled={busy}
                        onClick={() => void act('grant')}
                    >
                        <CheckIcon />
                        Grant
                    </Button>
                    <Button
                        size="sm"
                        variant="ghost"
                        disabled={busy}
                        onClick={() => void act('dismiss')}
                    >
                        Dismiss
                    </Button>
                </div>
            )}
        </li>
    );
}

const FIX_LABEL: Record<string, string> = {
    rule: 'Rule',
    skill: 'Skill',
    tool: 'Tool',
    memory: 'Lesson',
    card: 'Card',
    dismiss: 'One-off',
};

/** The daily meetings of this project's managers, and of the Directors and CEO about it. */
export function Meetings({ store, pid }: { store: Store; pid: string }) {
    const crew = new Set(
        store.droids.filter((d) => d.project === pid).map((d) => d.id),
    );
    const meetings = (store.meetings ?? []).filter(
        (m: Meeting) =>
            m.project === pid ||
            m.problems.some((p) => p.droid && crew.has(p.droid)),
    );
    if (meetings.length === 0) return null;
    return (
        <div className="grid gap-3">
            <div>
                <div className="font-medium">Daily meetings</div>
                <p className="text-sm text-muted-foreground">
                    Each manager meets once a day, Leads first, on what its
                    droids hit, and fixes the cause so it does not come back.
                    What it cannot fix goes up to the next meeting.
                </p>
            </div>
            <ul className="divide-y rounded-xl border">
                {meetings.map((m) => (
                    <li key={m.id} className="grid gap-2 px-4 py-3 text-sm">
                        <div className="flex flex-wrap items-center gap-2">
                            <span className="font-medium">
                                {droidName(store, m.host) ?? 'A manager'}
                            </span>
                            <span className="text-muted-foreground">
                                {m.day}
                            </span>
                            {m.status !== 'held' && (
                                <Badge
                                    variant="outline"
                                    className="text-[10px]"
                                >
                                    {m.status === 'queued'
                                        ? 'in progress'
                                        : 'did not happen'}
                                </Badge>
                            )}
                        </div>
                        {m.notes && (
                            <div className="whitespace-pre-line text-muted-foreground">
                                {m.notes}
                            </div>
                        )}
                        {m.problems.length > 0 && (
                            <ul className="grid gap-1.5">
                                {m.problems.map((p) => (
                                    <li key={p.id} className="flex gap-2">
                                        <Badge
                                            variant={
                                                p.status === 'fixed'
                                                    ? 'secondary'
                                                    : 'outline'
                                            }
                                            className="shrink-0 text-[10px]"
                                        >
                                            {p.status === 'fixed'
                                                ? (FIX_LABEL[p.fix ?? ''] ??
                                                  'Fixed')
                                                : p.status}
                                        </Badge>
                                        <span className="min-w-0">
                                            {p.summary}
                                            {p.occurrences > 1 &&
                                                ` (${p.occurrences} times)`}
                                            {p.detail && (
                                                <span className="block text-xs text-muted-foreground">
                                                    {p.cause
                                                        ? `${p.cause} `
                                                        : ''}
                                                    {p.detail}
                                                </span>
                                            )}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </li>
                ))}
            </ul>
        </div>
    );
}

/** Skill files that reach this project's droids; the person can remove any. */
export function Skills({ store, pid }: { store: Store; pid: string }) {
    const save = useSave();
    const [open, setOpen] = useState<number | null>(null);
    const crew = store.droids.filter((d) => d.project === pid);
    const departments = new Set(crew.map((d) => d.department));
    const ids = new Set(crew.map((d) => d.id));
    const skills = (store.skills ?? []).filter(
        (s: Skill) =>
            s.project === pid ||
            (s.scope === 'department' &&
                !s.project &&
                departments.has(s.department)) ||
            (s.scope === 'droid' && s.droid && ids.has(s.droid)),
    );
    if (skills.length === 0) return null;
    const audience = (s: Skill) =>
        s.scope === 'droid'
            ? (droidName(store, s.droid) ?? 'One droid')
            : s.scope === 'department'
              ? `${s.department} department`
              : 'This project';
    return (
        <div className="grid gap-3">
            <div>
                <div className="font-medium">Skills</div>
                <p className="text-sm text-muted-foreground">
                    Skill files managers wrote in their meetings. Droids find
                    them in .claude/skills when they run, and ask for one they
                    lack through the find-skill skill.
                </p>
            </div>
            <ul className="divide-y rounded-xl border">
                {skills.map((s) => (
                    <li
                        key={s.id}
                        className="flex items-start gap-3 px-4 py-2.5"
                    >
                        <div className="min-w-0 flex-1 text-sm">
                            <button
                                type="button"
                                className="text-left font-medium hover:underline"
                                onClick={() =>
                                    setOpen(open === s.id ? null : s.id)
                                }
                            >
                                {s.name}
                            </button>
                            <div className="text-muted-foreground">
                                {s.description}
                            </div>
                            {open === s.id && (
                                <pre className="mt-2 rounded-lg bg-muted p-3 text-xs whitespace-pre-wrap">
                                    {s.body}
                                </pre>
                            )}
                            <div className="mt-1 flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                                <Badge
                                    variant="outline"
                                    className="text-[10px]"
                                >
                                    {audience(s)}
                                </Badge>
                                {droidName(store, s.by) && (
                                    <span>by {droidName(store, s.by)}</span>
                                )}
                                {s.when && <span>{s.when}</span>}
                            </div>
                        </div>
                        <Button
                            size="icon"
                            variant="ghost"
                            aria-label="Remove skill"
                            onClick={() =>
                                void save('DELETE', `/factory/skills/${s.id}`)
                            }
                        >
                            <XIcon />
                        </Button>
                    </li>
                ))}
            </ul>
        </div>
    );
}
