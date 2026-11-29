import { useState } from 'react';
import { BrainIcon, PencilIcon, XIcon } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
import { MessageResponse } from '@/components/ai-elements/message';
import { useSave } from '@/factory/api';
import type { Store } from '@/factory/app';
import { LEVELS, type Lesson } from '@/factory/data';
import { Meetings, Skills } from '@/factory/growth';

/** The project's memory: the shared notes, then what the hierarchy learned that reaches this project. */
export function MemoryPanel({ store, pid }: { store: Store; pid: string }) {
    return (
        <div className="grid gap-6">
            <SharedMemory store={store} pid={pid} />
            <Meetings store={store} pid={pid} />
            <Skills store={store} pid={pid} />
            <Lessons store={store} pid={pid} />
        </div>
    );
}

/** Who reads a lesson, in plain words. */
function audience(l: Lesson): string {
    const from = l.level > 0 ? ` (${LEVELS[l.level]} and up)` : '';
    switch (l.scope) {
        case 'project':
            return `This project${from}`;
        case 'department':
            return `${l.department} department${from}`;
        case 'level':
            return `Every ${LEVELS[l.level] ?? 'droid'} and up`;
        default:
            return 'One droid';
    }
}

/** Facts the hierarchy wrote for this project, its departments and its levels; the person can forget any. */
function Lessons({ store, pid }: { store: Store; pid: string }) {
    const save = useSave();
    const crew = new Set(
        store.droids.filter((d) => d.project === pid).map((d) => d.id),
    );
    const lessons = (store.lessons ?? []).filter(
        (l) =>
            l.project === pid ||
            l.scope === 'department' ||
            l.scope === 'level' ||
            (l.scope === 'droid' && l.droid && crew.has(l.droid)),
    );
    if (lessons.length === 0) return null;
    const name = (slug?: string) => {
        const d = store.droids.find((x) => x.id === slug);
        return d ? `${d.unit} ${d.name}` : null;
    };
    return (
        <div className="grid gap-3">
            <div>
                <div className="font-medium">What the hierarchy learned</div>
                <p className="text-sm text-muted-foreground">
                    Facts managers wrote down. Each droid only reads the ones
                    for its project, its department and its level, so nothing
                    from another project reaches this one.
                </p>
            </div>
            <ul className="divide-y rounded-xl border">
                {lessons.map((l) => (
                    <li
                        key={l.id}
                        className="flex items-start gap-3 px-4 py-2.5"
                    >
                        <div className="min-w-0 flex-1 text-sm">
                            <div>{l.text}</div>
                            <div className="mt-1 flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                                <Badge
                                    variant="outline"
                                    className="text-[10px]"
                                >
                                    {audience(l)}
                                </Badge>
                                {name(l.by) && <span>by {name(l.by)}</span>}
                                {l.when && <span>{l.when}</span>}
                            </div>
                        </div>
                        <Button
                            size="icon"
                            variant="ghost"
                            aria-label="Forget"
                            onClick={() =>
                                void save('DELETE', `/factory/memories/${l.id}`)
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

/** The project's shared memory: what its droids noted for each other, editable by the person. */
function SharedMemory({ store, pid }: { store: Store; pid: string }) {
    const memory = store.memory?.[pid];
    const save = useSave();
    const [editing, setEditing] = useState(false);
    const [text, setText] = useState('');
    const [busy, setBusy] = useState(false);
    const by = store.droids.find((d) => d.id === memory?.by);

    const start = () => {
        setText(memory?.text ?? '');
        setEditing(true);
    };
    const submit = async () => {
        setBusy(true);
        const res = await save(
            'PUT',
            `/factory/projects/${encodeURIComponent(pid)}/memory`,
            { memory: text },
        );
        setBusy(false);
        if (res) setEditing(false);
    };

    if (editing)
        return (
            <div className="grid gap-3">
                <Textarea
                    aria-label="Shared memory"
                    value={text}
                    onChange={(e) => setText(e.target.value)}
                    className="min-h-[420px] font-mono text-sm"
                />
                <div className="flex justify-end gap-2">
                    <Button variant="outline" onClick={() => setEditing(false)}>
                        Cancel
                    </Button>
                    <Button disabled={busy} onClick={() => void submit()}>
                        Save memory
                    </Button>
                </div>
            </div>
        );

    if (!memory?.text)
        return (
            <div className="grid place-items-center gap-3 rounded-xl border border-dashed px-6 py-14 text-center">
                <BrainIcon className="size-8 text-muted-foreground" />
                <div className="text-lg font-semibold">
                    No shared memory yet
                </div>
                <p className="max-w-md text-muted-foreground">
                    Droids on this project note what the next droid should know
                    here: conventions, commands that work, gotchas and
                    decisions. Every run reads it.
                </p>
                <Button variant="outline" onClick={start}>
                    <PencilIcon />
                    Write the first notes
                </Button>
            </div>
        );

    return (
        <div className="grid gap-3">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <p className="text-sm text-muted-foreground">
                    Every droid on this project reads this before it works, and
                    adds what the next one should know.
                    {memory.updated &&
                        ` Updated ${memory.updated}${by ? ` by ${by.unit} ${by.name}` : ''}.`}
                </p>
                <Button variant="outline" onClick={start}>
                    <PencilIcon />
                    Edit
                </Button>
            </div>
            <div className="rounded-xl border p-5 text-sm">
                <MessageResponse>{memory.text}</MessageResponse>
            </div>
        </div>
    );
}
