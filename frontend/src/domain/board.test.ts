import { describe, expect, it } from "vitest";
import { age, branchUrl, cardKey, fileUrl, groupBySection, groupByStatus, newTaskCount, plainTaskText, progress, taskUrl } from "./board";
import type { BoardTask, Card } from "./model";

const task = (section: string | null, text = "t"): BoardTask => ({ text, depth: 0, line: 1, section, state: "pending", prs: [] });

describe("board", () => {
  it("agrupa tarjetas por columna", () => {
    const card = (status: Card["status"]) => ({ status }) as Card;
    const groups = groupByStatus([card("done"), card("todo"), card("done")]);
    expect(groups.done).toHaveLength(2);
    expect(groups.review).toHaveLength(0);
  });

  it("calcula porcentajes sin dividir por cero", () => {
    expect(progress({ total: 0, done: 0, review: 0 })).toEqual({ done: 0, review: 0 });
    expect(progress({ total: 4, done: 1, review: 2 })).toEqual({ done: 25, review: 50 });
  });

  it("agrupa tareas por secciones consecutivas", () => {
    const groups = groupBySection([task("A"), task("A"), task("B"), task("A")]);
    expect(groups.map((g) => [g.section, g.tasks.length])).toEqual([["A", 2], ["B", 1], ["A", 1]]);
  });

  it("calcula la antigüedad redondeada", () => {
    const now = new Date("2026-11-04T12:00:00Z");
    expect(age(null, now)).toBeNull();
    expect(age("2026-11-04T11:59:50Z", now)).toEqual({ unit: "now" });
    expect(age("2026-11-04T11:57:00Z", now)).toEqual({ unit: "minutes", value: 3 });
    expect(age("2026-11-04T09:00:00Z", now)).toEqual({ unit: "hours", value: 3 });
  });

  it("identifica la tarjeta por su clave, o por la ruta en tableros antiguos", () => {
    expect(cardKey({ key: "PLAN.md#uno", path: "PLAN.md" } as Card)).toBe("PLAN.md#uno");
    expect(cardKey({ path: "PLAN.md" } as Card)).toBe("PLAN.md");
  });

  it("quita el ancla de sección para enlazar líneas del fichero", () => {
    expect(fileUrl({ url: "https://github.com/o/r/blob/main/PLAN.md#uno" } as Card)).toBe("https://github.com/o/r/blob/main/PLAN.md");
    expect(fileUrl({ url: "https://github.com/o/r/blob/main/PLAN.md" } as Card)).toBe("https://github.com/o/r/blob/main/PLAN.md");
  });

  it("limpia enlaces y negritas del texto", () => {
    expect(plainTaskText("[**Cap 01**](01.md) — HTTP")).toBe("Cap 01 — HTTP");
  });

  it("cuenta las tareas nuevas de las PRs aparte del progreso", () => {
    const card = { total: 1, done: 0, review: 0, tasks: [task(null), { ...task(null), new: true, prs: [4] }] } as Card;
    expect(newTaskCount(card)).toBe(1);
    expect(newTaskCount({ tasks: [task(null)] } as Card)).toBe(0);
  });

  it("enlaza la rama codificando cada segmento", () => {
    expect(branchUrl("https://github.com/o/r", "feature/añadir #2")).toBe("https://github.com/o/r/tree/feature/a%C3%B1adir%20%232");
  });

  it("enlaza las tareas nuevas a los cambios de su PR y las demás a su línea", () => {
    const card = {
      url: "https://github.com/o/r/blob/main/PLAN.md#uno",
      pullRequests: [{ number: 4, title: "x", url: "https://github.com/o/r/pull/4", draft: false }],
    } as Card;
    expect(taskUrl(card, { ...task(null), line: 7 })).toBe("https://github.com/o/r/blob/main/PLAN.md#L7");
    expect(taskUrl(card, { ...task(null), new: true, prs: [4] })).toBe("https://github.com/o/r/pull/4/files");
  });
});
