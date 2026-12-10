// Modelo del frontend: la forma de los datos que maneja la interfaz.
// No sabe de dónde vienen (eso es el puerto ProjectsGateway).

export type CardStatus = "todo" | "in_progress" | "review" | "done";
/** `branch`: sin marcar en la principal, marcada en una rama reciente sin PR. */
export type TaskState = "pending" | "branch" | "review" | "done";

export interface PullRequestRef {
  number: number;
  title: string;
  url: string;
  draft: boolean;
}

/** Rama reciente sin PR que marca alguna tarea de la tarjeta. */
export interface BranchRef {
  name: string;
  lastCommitAt: string | null;
}

export interface BoardTask {
  text: string;
  depth: number;
  line: number;
  section: string | null;
  state: TaskState;
  /** Números de las PRs abiertas que marcan esta tarea (o que la añaden, si es nueva). */
  prs: number[];
  /** Ramas sin PR que la marcan. Falta en tableros anteriores a E09.4. */
  branches?: string[];
  /** Solo existe en alguna PR: se enseña pero no cuenta en el progreso. */
  new?: boolean;
}

export type GroupBy = "file" | "section";

export interface Card {
  /** Ruta del fichero, o ruta#ancla si el proyecto agrupa por sección. Falta en tableros antiguos. */
  key?: string;
  path: string;
  title: string;
  url: string;
  status: CardStatus;
  /** Fichero o sección que solo existe en alguna PR. */
  new?: boolean;
  /** Total, hechas y en revisión cuentan solo las tareas de la rama principal. */
  total: number;
  done: number;
  review: number;
  /** Tareas en curso en una rama sin PR. */
  branch?: number;
  pullRequests: PullRequestRef[];
  branches?: BranchRef[];
  tasks: BoardTask[];
}

export interface Summary {
  total: number;
  done: number;
  review: number;
  /** Tareas en curso en ramas sin PR. Falta en tableros anteriores a E09.4. */
  branch?: number;
  columns: Record<CardStatus, number>;
}

export interface Board {
  branch: string;
  repositoryUrl: string;
  generatedAt: string;
  summary: Summary;
  cards: Card[];
}

export interface Project {
  id: number;
  repository: string;
  branch: string | null;
  paths: string[];
  name: string | null;
  label: string;
  groupBy: GroupBy;
}

export interface ProjectListItem extends Project {
  summary: Summary | null;
  syncedAt: string | null;
  error: string | null;
}

export interface ProjectBoard {
  project: Project;
  board: Board | null;
  error: string | null;
  attemptedAt: string | null;
}

export interface Repository {
  fullName: string;
  defaultBranch: string;
  private: boolean;
  description: string | null;
  url: string;
}

export interface ProjectInput {
  repository?: string;
  branch: string | null;
  paths: string[];
  name: string | null;
  groupBy: GroupBy;
}

/** Paso de la sesión: configuración inicial, contraseña, segundo factor o dentro. */
export type AuthState = "setup" | "login" | "two_factor" | "authenticated";

export interface AuthStatus {
  state: AuthState;
  /** Solo con la sesión iniciada. */
  recoveryCodesLeft?: number;
}

/** Secreto TOTP propuesto en la configuración inicial. */
export interface TotpEnrollment {
  secret: string;
  otpauthUri: string;
}
