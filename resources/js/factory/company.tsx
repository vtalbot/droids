import { useState } from 'react';
import { CheckIcon, InboxIcon, Undo2Icon, XIcon } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Progress } from '@/components/ui/progress';
import { Textarea } from '@/components/ui/textarea';
import { MessageResponse } from '@/components/ai-elements/message';
import { useSave } from '@/factory/api';
import type { Store } from '@/factory/app';
import type { Company } from '@/factory/data';
import { ToolRequests } from '@/factory/growth';
import { OrgChart } from '@/factory/org-chart';

type Inbox = Company['inbox'][number];
type Decision = Company['decisions'][number];

const HEALTH: Record<
    Company['portfolio'][number]['health'],
    { label: string; cls: string }
> = {
    attention: { label: 'Needs you', cls: 'bg-needs/15 text-needs' },
    deciding: { label: 'Droids deciding', cls: 'bg-muted text-foreground' },
    moving: { label: 'Moving', cls: 'bg-primary/10 text-primary' },
    idle: { label: 'Quiet', cls: 'bg-muted text-muted-foreground' },
};

/**
 * The person's global view: what only they decide, every project in one row,
 * the CEO's latest look, and the decisions droids made, any of which they can reverse.
 */
export function CompanyView({
    store,
    openProject,
}: {
    store: Store;
    openProject: (slug: string) => void;
}) {
    const company = store.company;
    const name = (slug?: string | null) => {
        const d = store.droids.find((x) => x.id === slug);
        return d ? `${d.unit} ${d.name}` : null;
    };
    const projectName = (slug?: string) =>
        store.projects.find((p) => p.id === slug)?.name ?? slug ?? '';
    const waiting = company?.inbox.length ?? 0;
    return (
        <div>
            <div className="blueprint border-b px-4 pt-7 pb-5 md:px-6">
                <h1 className="text-3xl font-semibold tracking-tight md:text-4xl">
                    Company
                </h1>
                <p className="mt-1.5 text-muted-foreground">
                    {store.projects.length} projects, run by the droid
                    hierarchy.{' '}
                    {waiting > 0
                        ? `${waiting} ${waiting === 1 ? 'thing needs' : 'things need'} you.`
                        : 'Nothing needs you right now.'}
                </p>
            </div>
            <div className="grid gap-8 p-4 md:p-6">
                {company && company.inbox.length > 0 && (
                    <section className="grid gap-3">
                        <SectionTitle
                            title="Needs you"
                            text="Reserved matters no droid decides (money, secrets, production, deletes and outside messages), and cards every seat passed on."
                        />
                        <ul className="divide-y rounded-xl border">
                            {company.inbox.map((e) => (
                                <InboxRow
                                    key={e.id}
                                    e={e}
                                    projectName={projectName(e.project)}
                                    by={name(e.by) ?? name(e.from)}
                                />
                            ))}
                        </ul>
                    </section>
                )}

                <section className="grid gap-3">
                    <SectionTitle
                        title="Portfolio"
                        text="Each project at a glance. Open one to see its board and crew."
                    />
                    <div className="overflow-x-auto rounded-xl border">
                        <table className="w-full min-w-[760px] text-sm">
                            <thead className="border-b text-left text-xs text-muted-foreground">
                                <tr>
                                    <th className="px-4 py-2 font-medium">
                                        Project
                                    </th>
                                    <th className="px-4 py-2 font-medium">
                                        Milestone
                                    </th>
                                    <th className="px-4 py-2 font-medium">
                                        Cards
                                    </th>
                                    <th className="px-4 py-2 font-medium">
                                        Last release
                                    </th>
                                    <th className="px-4 py-2 font-medium">
                                        State
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {(company?.portfolio ?? []).map((r) => {
                                    const p = store.projects.find(
                                        (x) => x.id === r.project,
                                    );
                                    const h = HEALTH[r.health];
                                    return (
                                        <tr
                                            key={r.project}
                                            className="cursor-pointer hover:bg-muted/50"
                                            onClick={() =>
                                                openProject(r.project)
                                            }
                                        >
                                            <td className="px-4 py-3">
                                                <div className="flex items-center gap-2 font-medium">
                                                    <span
                                                        className="size-2.5 rounded-full"
                                                        style={{
                                                            background:
                                                                p?.color,
                                                        }}
                                                    />
                                                    {p?.name ?? r.project}
                                                </div>
                                            </td>
                                            <td className="px-4 py-3">
                                                {r.milestone ? (
                                                    <div className="grid max-w-[220px] gap-1">
                                                        <div className="truncate">
                                                            {r.milestone.name}
                                                            {r.milestone.due &&
                                                                ` · ${r.milestone.due}`}
                                                        </div>
                                                        <Progress
                                                            value={
                                                                r.milestone
                                                                    .total
                                                                    ? (r
                                                                          .milestone
                                                                          .done /
                                                                          r
                                                                              .milestone
                                                                              .total) *
                                                                      100
                                                                    : 0
                                                            }
                                                        />
                                                        <div className="text-xs text-muted-foreground">
                                                            {r.milestone.done}{' '}
                                                            of{' '}
                                                            {r.milestone.total}{' '}
                                                            done
                                                        </div>
                                                    </div>
                                                ) : (
                                                    <span className="text-muted-foreground">
                                                        No open milestone
                                                    </span>
                                                )}
                                            </td>
                                            <td className="px-4 py-3 text-muted-foreground">
                                                {r.progress} building,{' '}
                                                {r.review} in review, {r.ready}{' '}
                                                ready, {r.done} done
                                                {r.deciding > 0 &&
                                                    `, ${r.deciding} being decided`}
                                            </td>
                                            <td className="px-4 py-3 text-muted-foreground">
                                                {r.release
                                                    ? `${r.release.tag} (${r.release.state})${r.release.when ? `, ${r.release.when}` : ''}`
                                                    : 'None yet'}
                                            </td>
                                            <td className="px-4 py-3">
                                                <span
                                                    className={`rounded-full px-2 py-0.5 text-xs font-medium ${h.cls}`}
                                                >
                                                    {h.label}
                                                </span>
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                </section>

                <section className="grid gap-3">
                    <SectionTitle
                        title="CEO digest"
                        text="The CEO's latest look at every project, the briefs it sent down and what came back."
                    />
                    {company?.digest ? (
                        <div className="grid gap-4 rounded-xl border p-5 text-sm">
                            <div className="text-xs text-muted-foreground">
                                {name(company.digest.ceo) ?? 'The CEO'}
                                {company.digest.when &&
                                    `, ${company.digest.when}`}
                            </div>
                            {company.digest.message && (
                                <MessageResponse>
                                    {company.digest.message}
                                </MessageResponse>
                            )}
                            {(company.digest.briefs ?? []).length > 0 && (
                                <ul className="grid gap-2 border-t pt-3">
                                    {company.digest.briefs?.map((b, i) => (
                                        <li key={i}>
                                            <div>
                                                <span className="font-medium">
                                                    {name(b.droid) ?? 'A droid'}
                                                </span>
                                                : {b.brief}
                                            </div>
                                            <div className="text-xs text-muted-foreground">
                                                {b.report ??
                                                    (b.status === 'failed'
                                                        ? 'Could not finish.'
                                                        : 'Working on it.')}
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            )}
                            {company.digest.followUp && (
                                <div className="border-t pt-3">
                                    <MessageResponse>
                                        {company.digest.followUp}
                                    </MessageResponse>
                                </div>
                            )}
                        </div>
                    ) : (
                        <p className="rounded-xl border border-dashed px-5 py-6 text-sm text-muted-foreground">
                            No digest yet. Add a CEO droid on the Droids page
                            and it looks at the portfolio every few hours.
                        </p>
                    )}
                </section>

                {company && company.unsolved.length > 0 && (
                    <section className="grid gap-3">
                        <SectionTitle
                            title="Problems nobody could fix"
                            text="Raised in the daily meetings and passed up to the top without a fix. Often a missing tool or access only you can add."
                        />
                        <ul className="divide-y rounded-xl border">
                            {company.unsolved.map((p) => (
                                <UnsolvedRow
                                    key={p.id}
                                    p={p}
                                    who={name(p.droid)}
                                    projectName={projectName(p.project)}
                                />
                            ))}
                        </ul>
                    </section>
                )}

                <ToolRequests store={store} project="all" />

                <section className="grid gap-3">
                    <SectionTitle
                        title="Decision log"
                        text={`What the hierarchy decided in the last two weeks. Reverse any decision with your own answer and the card goes on with it.`}
                    />
                    {company && company.decisions.length > 0 ? (
                        <ul className="divide-y rounded-xl border">
                            {company.decisions.map((d) => (
                                <DecisionRow
                                    key={d.id}
                                    d={d}
                                    by={d.person ? 'You' : name(d.by)}
                                    projectName={projectName(d.project)}
                                />
                            ))}
                        </ul>
                    ) : (
                        <p className="rounded-xl border border-dashed px-5 py-6 text-sm text-muted-foreground">
                            No decisions yet. When a droid gets stuck, the seat
                            above it decides and the decision shows here.
                        </p>
                    )}
                </section>

                <OrgChart store={store} project="all" />
            </div>
        </div>
    );
}

function SectionTitle({ title, text }: { title: string; text: string }) {
    return (
        <div>
            <div className="font-medium">{title}</div>
            <p className="text-sm text-muted-foreground">{text}</p>
        </div>
    );
}

const cardLabel = (projectName: string, card?: { n: number; title: string }) =>
    card ? `${projectName} #${card.n} ${card.title}` : projectName;

function InboxRow({
    e,
    projectName,
    by,
}: {
    e: Inbox;
    projectName: string;
    by: string | null;
}) {
    const save = useSave();
    const [answer, setAnswer] = useState('');
    const [busy, setBusy] = useState(false);
    const send = async (path: 'answer' | 'hand-back') => {
        setBusy(true);
        await save(
            'POST',
            `/factory/escalations/${e.id}/${path}`,
            path === 'answer' ? { answer } : { note: answer || null },
        );
        setBusy(false);
    };
    return (
        <li className="grid gap-2 px-4 py-3 text-sm">
            <div className="flex flex-wrap items-center gap-2">
                <InboxIcon className="size-4 text-needs" />
                <span className="font-medium">
                    {cardLabel(projectName, e.card)}
                </span>
                <Badge variant="outline" className="text-[10px]">
                    {e.status === 'reserved'
                        ? (e.categoryLabel ?? 'Reserved')
                        : 'Nobody could decide'}
                </Badge>
            </div>
            <div>{e.question ?? e.problem}</div>
            {e.question && (
                <div className="text-muted-foreground">{e.problem}</div>
            )}
            {e.recommendation && (
                <div className="text-muted-foreground">
                    Recommendation{by ? ` from ${by}` : ''}: {e.recommendation}
                </div>
            )}
            {!e.recommendation && e.options && e.options.length > 0 && (
                <ul className="list-disc pl-5 text-muted-foreground">
                    {e.options.map((o, i) => (
                        <li key={i}>{o}</li>
                    ))}
                </ul>
            )}
            <Textarea
                aria-label="Your answer"
                placeholder="Your answer"
                value={answer}
                onChange={(ev) => setAnswer(ev.target.value)}
                className="min-h-16"
            />
            <div className="flex flex-wrap gap-2">
                <Button
                    size="sm"
                    disabled={busy || answer.trim() === ''}
                    onClick={() => void send('answer')}
                >
                    <CheckIcon />
                    Answer
                </Button>
                <Button
                    size="sm"
                    variant="ghost"
                    disabled={busy}
                    onClick={() => void send('hand-back')}
                >
                    <Undo2Icon />
                    Let the droids decide
                </Button>
            </div>
        </li>
    );
}

function DecisionRow({
    d,
    by,
    projectName,
}: {
    d: Decision;
    by: string | null;
    projectName: string;
}) {
    const save = useSave();
    const [open, setOpen] = useState(false);
    const [answer, setAnswer] = useState('');
    const [busy, setBusy] = useState(false);
    const reverse = async () => {
        setBusy(true);
        const res = await save('POST', `/factory/escalations/${d.id}/answer`, {
            answer,
        });
        setBusy(false);
        if (res) setOpen(false);
    };
    return (
        <li className="grid gap-1.5 px-4 py-3 text-sm">
            <div className="flex flex-wrap items-center gap-2">
                <span className="font-medium">
                    {cardLabel(projectName, d.card)}
                </span>
                {d.verb && (
                    <Badge variant="outline" className="text-[10px]">
                        {d.verb}
                    </Badge>
                )}
                {d.reverses && (
                    <Badge variant="secondary" className="text-[10px]">
                        reversed {d.reverses}
                    </Badge>
                )}
            </div>
            <div className="text-muted-foreground">{d.problem}</div>
            {d.answer && <div>{d.answer}</div>}
            <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                {by && <span>by {by}</span>}
                {d.when && <span>{d.when}</span>}
                {!open && (
                    <Button
                        size="sm"
                        variant="ghost"
                        className="h-6 px-2 text-xs"
                        onClick={() => setOpen(true)}
                    >
                        Reverse
                    </Button>
                )}
            </div>
            {open && (
                <div className="grid gap-2">
                    <Textarea
                        aria-label="Your decision"
                        placeholder="What should happen instead"
                        value={answer}
                        onChange={(ev) => setAnswer(ev.target.value)}
                        className="min-h-16"
                    />
                    <div className="flex gap-2">
                        <Button
                            size="sm"
                            disabled={busy || answer.trim() === ''}
                            onClick={() => void reverse()}
                        >
                            Reverse with my answer
                        </Button>
                        <Button
                            size="sm"
                            variant="ghost"
                            onClick={() => setOpen(false)}
                        >
                            Cancel
                        </Button>
                    </div>
                </div>
            )}
        </li>
    );
}

function UnsolvedRow({
    p,
    who,
    projectName,
}: {
    p: Company['unsolved'][number];
    who: string | null;
    projectName: string;
}) {
    const save = useSave();
    return (
        <li className="flex items-start gap-3 px-4 py-2.5 text-sm">
            <div className="min-w-0 flex-1">
                <div>{p.summary}</div>
                <div className="mt-1 text-xs text-muted-foreground">
                    {[projectName, who, p.note, p.when]
                        .filter(Boolean)
                        .join(' · ')}
                </div>
            </div>
            <Button
                size="icon"
                variant="ghost"
                aria-label="Dismiss"
                onClick={() =>
                    void save('POST', `/factory/problems/${p.id}/dismiss`)
                }
            >
                <XIcon />
            </Button>
        </li>
    );
}
