// Reglas de presentación puras (sin React): fáciles de testear y de cambiar.
import type { BoardTask, Card, CardStatus, Summary } from "./model";

/** Columnas del tablero en orden. Sus nombres están en i18n/messages. */
export const COLUMNS: CardStatus[] = ["todo", "in_progress", "review", "done"];

export function groupByStatus(cards: Card[]): Record<CardStatus, Card[]> {
  const groups: Record<CardStatus, Card[]> = { todo: [], in_progress: [], review: [], done: [] };
  for (const card of cards) groups[card.status].push(card);
  return groups;
}

/** Porcentajes para la barra: hecho y en revisión, sobre el total. */
export function progress(s: Pick<Summary, "total" | "done" | "review">): { done: number; review: number } {
  if (s.total === 0) return { done: 0, review: 0 };
  return { done: (s.done / s.total) * 100, review: (s.review / s.total) * 100 };
}

/** Agrupa las tareas por sección manteniendo el orden del fichero. */
export function groupBySection(tasks: BoardTask[]): { section: string | null; tasks: BoardTask[] }[] {
  const groups: { section: string | null; tasks: BoardTask[] }[] = [];
  for (const task of tasks) {
    const last = groups[groups.length - 1];
    if (last && last.section === task.section) last.tasks.push(task);
    else groups.push({ section: task.section, tasks: [task] });
  }
  return groups;
}

/** Antigüedad redondeada, sin texto: el idioma la formatea en i18n/messages. */
export type Age = { unit: "now" } | { unit: "minutes" | "hours" | "days"; value: number };

export function age(iso: string | null, now: Date = new Date()): Age | null {
  if (!iso) return null;
  const seconds = Math.round((now.getTime() - new Date(iso).getTime()) / 1000);
  if (seconds < 45) return { unit: "now" };
  const minutes = Math.round(seconds / 60);
  if (minutes < 60) return { unit: "minutes", value: minutes };
  const hours = Math.round(minutes / 60);
  if (hours < 24) return { unit: "hours", value: hours };
  return { unit: "days", value: Math.round(hours / 24) };
}

/** Quita el formato markdown de enlace/énfasis para mostrar el texto de una tarea. */
export function plainTaskText(text: string): string {
  return text
    .replace(/!?\[([^\]]*)\]\([^)]*\)/g, "$1")
    .replace(/\*\*|__|~~/g, "")
    .trim();
}

/** Clave estable de la tarjeta. Los tableros guardados antes de E09.2 no la traen: entonces es la ruta. */
export function cardKey(card: Card): string {
  return card.key ?? card.path;
}

/** Enlace al fichero sin el ancla de sección, para añadir el de una línea (#L12). */
export function fileUrl(card: Card): string {
  return card.url.replace(/#.*$/, "");
}

/** Tareas que añaden las PRs: se enseñan pero no cuentan en el progreso. */
export function newTaskCount(card: Card): number {
  return card.tasks.filter((t) => t.new).length;
}

/** Página de la rama en GitHub. Cada segmento se codifica; las barras se quedan. */
export function branchUrl(repositoryUrl: string, branch: string): string {
  return `${repositoryUrl}/tree/${branch.split("/").map(encodeURIComponent).join("/")}`;
}

/**
 * Enlace de una tarea: su línea en la rama principal o, si es nueva, los
 * cambios de la PR que la añade (en la principal aún no existe).
 */
export function taskUrl(card: Card, task: BoardTask): string {
  if (task.new) {
    const pr = card.pullRequests.find((p) => task.prs.includes(p.number));
    if (pr) return `${pr.url}/files`;
  }
  return `${fileUrl(card)}#L${task.line}`;
}
