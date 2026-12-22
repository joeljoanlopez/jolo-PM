import { CheckSquare2, Clock, ExternalLink, GitBranch, GitPullRequest, Square } from "lucide-react";
import { branchUrl, groupBySection, newTaskCount, plainTaskText, taskUrl } from "../../domain/board";
import type { BoardTask, Card, TaskState } from "../../domain/model";
import { ProgressBar } from "../components/ProgressBar";
import { Modal } from "../components/ui";
import { useI18n } from "../i18n";
import { NewBadge } from "./CardView";

const stateIcon: Record<TaskState, { Icon: typeof Square; color: string }> = {
  done: { Icon: CheckSquare2, color: "text-emerald-600 dark:text-emerald-400" },
  review: { Icon: Clock, color: "text-amber-500" },
  branch: { Icon: GitBranch, color: "text-sky-500" },
  pending: { Icon: Square, color: "text-zinc-400" },
};

export function CardDetail({ card, repositoryUrl, onClose }: { card: Card; repositoryUrl: string; onClose: () => void }) {
  const { t } = useI18n();
  const prsByNumber = new Map(card.pullRequests.map((pr) => [pr.number, pr]));
  const added = newTaskCount(card);

  return (
    <Modal
      wide
      onClose={onClose}
      title={
        <div>
          <div>
            {card.new && <NewBadge title={t.common.newCardHint} />}
            {plainTaskText(card.title)}
          </div>
          <a href={card.url} target="_blank" rel="noreferrer" className="mt-0.5 inline-flex items-center gap-1 font-mono text-xs font-normal text-zinc-500 hover:text-indigo-600 dark:hover:text-indigo-400">
            {card.path} <ExternalLink className="size-3" aria-hidden />
          </a>
        </div>
      }
    >
      {!card.new && (
        <div className="flex items-center gap-3">
          <ProgressBar total={card.total} done={card.done} review={card.review} className="flex-1" />
          <span className="text-sm text-zinc-500 tabular-nums">{card.done}/{card.total}</span>
        </div>
      )}
      {added > 0 && (
        <p className="mt-1 text-xs text-indigo-600 dark:text-indigo-400">
          {t.common.newTasks(added)} · {card.new ? t.common.newCardHint : t.common.newTasksHint}
        </p>
      )}

      {(card.pullRequests.length > 0 || (card.branches ?? []).length > 0) && (
        <ul className="mt-4 space-y-1">
          {card.pullRequests.map((pr) => (
            <li key={pr.number}>
              <a href={pr.url} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1.5 text-sm text-amber-700 hover:underline dark:text-amber-400">
                <GitPullRequest className="size-4" aria-hidden /> #{pr.number} {pr.title}{pr.draft && ` (${t.common.draft})`}
              </a>
            </li>
          ))}
          {(card.branches ?? []).map((branch) => (
            <li key={branch.name}>
              <a href={branchUrl(repositoryUrl, branch.name)} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1.5 text-sm text-sky-700 hover:underline dark:text-sky-400">
                <GitBranch className="size-4" aria-hidden /> {t.task.inBranch(branch.name)}
              </a>
            </li>
          ))}
        </ul>
      )}

      <div className="mt-4 space-y-4">
        {groupBySection(card.tasks).map((group, i) => (
          <section key={i}>
            {group.section && <h3 className="mb-1.5 text-xs font-semibold tracking-wide text-zinc-500 uppercase">{group.section}</h3>}
            <ul className="space-y-1">
              {group.tasks.map((task, j) => (
                <TaskRow
                  key={j}
                  task={task}
                  url={taskUrl(card, task)}
                  repositoryUrl={repositoryUrl}
                  prs={task.prs.map((n) => prsByNumber.get(n)).filter((p) => p !== undefined)}
                />
              ))}
            </ul>
          </section>
        ))}
      </div>
    </Modal>
  );
}

function TaskRow({ task, url, repositoryUrl, prs }: { task: BoardTask; url: string; repositoryUrl: string; prs: Card["pullRequests"] }) {
  const { t } = useI18n();
  const { Icon, color } = stateIcon[task.state];
  const branches = task.branches ?? [];
  const label = task.state === "branch" && branches.length > 0 ? t.task.inBranch(branches.join(", ")) : t.task[task.state];

  return (
    <li className="flex items-start gap-2 text-sm" style={{ paddingLeft: `${task.depth * 1.25}rem` }}>
      <Icon className={`mt-0.5 size-4 shrink-0 ${color}`} aria-label={label} />
      <a href={url} target="_blank" rel="noreferrer" className={`min-w-0 flex-1 hover:underline ${task.state === "done" ? "text-zinc-500 line-through decoration-zinc-400/60" : ""} ${task.new ? "text-indigo-700 dark:text-indigo-300" : ""}`}>
        {task.new && <NewBadge title={t.common.newTasksHint} />}
        {plainTaskText(task.text)}
      </a>
      {branches.map((branch) => (
        <a key={branch} href={branchUrl(repositoryUrl, branch)} target="_blank" rel="noreferrer" className="inline-flex shrink-0 items-center gap-0.5 text-xs text-sky-700 hover:underline dark:text-sky-400" title={t.task.inBranch(branch)}>
          <GitBranch className="size-3" aria-hidden />{branch}
        </a>
      ))}
      {prs.map((pr) => (
        <a key={pr.number} href={pr.url} target="_blank" rel="noreferrer" className="shrink-0 text-xs text-amber-700 hover:underline dark:text-amber-400" title={pr.title}>
          #{pr.number}
        </a>
      ))}
    </li>
  );
}
