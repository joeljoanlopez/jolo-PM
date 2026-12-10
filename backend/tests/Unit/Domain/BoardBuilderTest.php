<?php

declare(strict_types=1);

namespace Tests\Unit\Domain;

use App\Domain\Model\Branch;
use App\Domain\Model\GroupBy;
use App\Domain\Model\PullRequest;
use App\Domain\Service\BoardBuilder;
use App\Domain\Service\MarkdownTaskParser;
use PHPUnit\Framework\TestCase;

final class BoardBuilderTest extends TestCase
{
    private MarkdownTaskParser $parser;

    protected function setUp(): void
    {
        $this->parser = new MarkdownTaskParser();
    }

    public function test_column_follows_checkboxes_on_main_branch(): void
    {
        $board = $this->build([
            'todo.md' => "- [ ] a\n- [ ] b",
            'doing.md' => "- [x] a\n- [ ] b",
            'done.md' => "- [x] a\n- [x] b",
            'sin-tareas.md' => "# Solo texto",
        ]);

        $this->assertSame(
            ['doing.md' => 'in_progress', 'done.md' => 'done', 'todo.md' => 'todo'],
            array_column(array_map(fn ($c) => ['p' => $c->path, 's' => $c->status->value], $board->cards), 's', 'p'),
        );
    }

    public function test_task_checked_in_open_pr_is_in_review(): void
    {
        $pr = new PullRequest(7, 'Cap 1', 'https://github.com/o/r/pull/7', false, 'abc');
        $board = $this->build(
            ['plan.md' => "- [x] a\n- [ ] b\n- [ ] c"],
            ['plan.md' => [[$pr, "- [x] a\n- [x] b\n- [ ] c"]]],
        );

        $card = $board->cards[0];
        $this->assertSame('review', $card->status->value);
        $this->assertSame([1, 1], [$card->done, $card->review]);
        $this->assertSame(['done', 'review', 'pending'], array_map(fn ($t) => $t['state']->value, $card->tasks));
        $this->assertSame([7], $card->tasks[1]['prs']);
        $this->assertSame([$pr], $card->pullRequests);
    }

    public function test_pr_that_touches_file_without_checking_tasks_is_ignored(): void
    {
        $pr = new PullRequest(3, 'Typo', 'u', false, 'abc');
        $board = $this->build(
            ['plan.md' => "- [ ] a"],
            ['plan.md' => [[$pr, "Arreglo una errata\n- [ ] a"]]],
        );

        $this->assertSame('todo', $board->cards[0]->status->value);
        $this->assertSame([], $board->cards[0]->pullRequests);
    }

    public function test_done_wins_over_review(): void
    {
        $pr = new PullRequest(1, 'x', 'u', false, 'abc');
        $board = $this->build(['plan.md' => '- [x] a'], ['plan.md' => [[$pr, '- [x] a']]]);

        $this->assertSame('done', $board->cards[0]->status->value);
    }

    public function test_summary_counts_columns_and_tasks(): void
    {
        $summary = $this->build(['a.md' => "- [x] a\n- [ ] b", 'b.md' => '- [ ] c'])->summary();

        $this->assertSame(['total' => 3, 'done' => 1, 'review' => 0], array_slice($summary, 0, 3));
        $this->assertSame(['todo' => 1, 'in_progress' => 1, 'review' => 0, 'done' => 0], $summary['columns']);
    }

    public function test_card_url_points_to_file_on_branch(): void
    {
        $board = $this->build(['docs/plan/E01 x.md' => '- [ ] a']);

        $this->assertSame('https://github.com/o/r/blob/main/docs/plan/E01%20x.md', $board->cards[0]->url);
    }

    public function test_file_mode_keys_cards_by_path(): void
    {
        $board = $this->build(['plan.md' => "# Plan\n## A\n- [ ] a\n## B\n- [ ] b"]);

        $this->assertCount(1, $board->cards);
        $this->assertSame('plan.md', $board->cards[0]->key);
        $this->assertSame('Plan', $board->cards[0]->title);
    }

    public function test_section_mode_makes_one_card_per_level_two_heading(): void
    {
        $plan = "# Plan\n";
        foreach (['Uno', 'Dos', 'Tres', 'Cuatro', 'Cinco'] as $i => $name) {
            $plan .= "## $name\n- [x] hecho $i\n- [ ] pendiente $i\n";
        }
        $board = $this->build(['PLAN.md' => $plan], [], GroupBy::Section);

        $this->assertSame(
            ['Plan/Uno', 'Plan/Dos', 'Plan/Tres', 'Plan/Cuatro', 'Plan/Cinco'],
            array_map(fn ($c) => $c->title, $board->cards),
        );
        $this->assertSame(
            ['PLAN.md#uno', 'PLAN.md#dos', 'PLAN.md#tres', 'PLAN.md#cuatro', 'PLAN.md#cinco'],
            array_map(fn ($c) => $c->key, $board->cards),
        );
        $this->assertSame(['PLAN.md'], array_values(array_unique(array_map(fn ($c) => $c->path, $board->cards))));
        $this->assertSame([2, 1], [$board->cards[0]->total, $board->cards[0]->done]);
        $this->assertSame('in_progress', $board->cards[0]->status->value);
    }

    public function test_section_status_follows_its_own_checkboxes(): void
    {
        $plan = "## Hecha\n- [x] a\n## Por hacer\n- [ ] b\n## A medias\n- [x] c\n- [ ] d";
        $board = $this->build(['plan.md' => $plan], [], GroupBy::Section);

        $this->assertSame(['done', 'todo', 'in_progress'], array_map(fn ($c) => $c->status->value, $board->cards));
    }

    public function test_checkboxes_before_first_section_go_to_a_card_titled_like_the_file(): void
    {
        $board = $this->build([
            'docs/plan.md' => "# Mi plan\n- [ ] suelta\n### Detalle\n- [x] sin sección de nivel 2\n"
                . "## Sección\n- [ ] a",
            'notas.md' => "- [ ] sin título\n## S\n- [ ] b",
        ], [], GroupBy::Section);

        $this->assertSame(
            [
                'docs/plan.md' => 'Mi plan',
                'docs/plan.md#sección' => 'Mi plan/Sección',
                'notas.md' => 'notas',
                'notas.md#s' => 'notas/S',
            ],
            array_column(array_map(fn ($c) => ['k' => $c->key, 't' => $c->title], $board->cards), 't', 'k'),
        );
        $this->assertSame(['suelta', 'sin sección de nivel 2'], array_column($board->cards[0]->tasks, 'text'));
        $this->assertSame('https://github.com/o/r/blob/main/docs/plan.md', $board->cards[0]->url);
    }

    public function test_subsections_stay_in_their_level_two_card(): void
    {
        $plan = "## Backend\n- [x] a\n### API\n- [ ] b\n## Frontend\n- [ ] c";
        $board = $this->build(['plan.md' => $plan], [], GroupBy::Section);

        $this->assertSame(['plan/Backend', 'plan/Frontend'], array_map(fn ($c) => $c->title, $board->cards));
        $this->assertSame(['Backend', 'API'], array_column($board->cards[0]->tasks, 'section'));
    }

    public function test_sections_without_checkboxes_have_no_card(): void
    {
        $board = $this->build(['plan.md' => "## Objetivo\nTexto\n## Subtareas\n- [ ] a"], [], GroupBy::Section);

        $this->assertSame(['plan.md#subtareas'], array_map(fn ($c) => $c->key, $board->cards));
    }

    public function test_section_card_url_has_github_anchor(): void
    {
        $plan = "# E09.2 — Tarjeta\n## Criterios de aceptación\n- [ ] a";
        $board = $this->build(['docs/E09 x.md' => $plan], [], GroupBy::Section);

        $this->assertSame(
            'https://github.com/o/r/blob/main/docs/E09%20x.md#criterios-de-aceptación',
            $board->cards[0]->url,
        );
    }

    public function test_repeated_section_names_get_distinct_keys(): void
    {
        $board = $this->build(['plan.md' => "## Tareas\n- [ ] a\n## Tareas\n- [ ] b"], [], GroupBy::Section);

        $this->assertSame(['plan.md#tareas', 'plan.md#tareas-1'], array_map(fn ($c) => $c->key, $board->cards));
        $this->assertStringEndsWith('#tareas-1', $board->cards[1]->url);
    }

    public function test_pr_checking_a_task_moves_only_its_section_to_review(): void
    {
        $pr = new PullRequest(9, 'B', 'u', false, 'abc');
        $board = $this->build(
            ['plan.md' => "## A\n- [ ] a\n## B\n- [ ] b"],
            ['plan.md' => [[$pr, "## A\n- [ ] a\n## B\n- [x] b"]]],
            GroupBy::Section,
        );

        $this->assertSame(['todo', 'review'], array_map(fn ($c) => $c->status->value, $board->cards));
        $this->assertSame([], $board->cards[0]->pullRequests);
        $this->assertSame([$pr], $board->cards[1]->pullRequests);
    }

    public function test_tasks_added_by_a_pr_are_shown_as_new_without_changing_progress(): void
    {
        $pr = new PullRequest(4, 'Más tareas', 'u', false, 'abc');
        $board = $this->build(
            ['plan.md' => "- [x] a\n- [ ] b"],
            ['plan.md' => [[$pr, "- [ ] primera\n- [x] a\n- [ ] nueva\n- [x] hecha en la PR\n- [ ] b"]]],
        );

        $card = $board->cards[0];
        $this->assertSame(
            [
                ['primera', 'pending', true, [4]],
                ['a', 'done', false, []],
                ['nueva', 'pending', true, [4]],
                ['hecha en la PR', 'review', true, [4]],
                ['b', 'pending', false, []],
            ],
            array_map(fn ($t) => [$t['text'], $t['state']->value, $t['new'], $t['prs']], $card->tasks),
        );
        $this->assertSame([2, 1, 0], [$card->total, $card->done, $card->review]);
        $this->assertSame('in_progress', $card->status->value);
        $this->assertSame([$pr], $card->pullRequests);
        $this->assertSame(['total' => 2, 'done' => 1, 'review' => 0], array_slice($board->summary(), 0, 3));
    }

    public function test_same_new_task_in_two_prs_is_listed_once_with_both_numbers(): void
    {
        $a = new PullRequest(5, 'A', 'u', false, 'a');
        $b = new PullRequest(3, 'B', 'u', false, 'b');
        $board = $this->build(
            ['plan.md' => '- [ ] a'],
            ['plan.md' => [[$a, "- [ ] a\n- [ ] nueva"], [$b, "- [ ] a\n- [ ] nueva"]]],
        );

        $this->assertSame(['a', 'nueva'], array_column($board->cards[0]->tasks, 'text'));
        $this->assertSame([3, 5], $board->cards[0]->tasks[1]['prs']);
        $this->assertSame([3, 5], array_map(fn ($pr) => $pr->number, $board->cards[0]->pullRequests));
    }

    public function test_file_created_by_a_pr_is_a_new_card_in_review(): void
    {
        $pr = new PullRequest(8, 'E05', 'u', false, 'cafe');
        $board = $this->build(
            ['docs/E01.md' => '- [ ] a'],
            ['docs/E05.md' => [[$pr, "# E05 — API\n- [ ] x\n- [x] y"]]],
        );

        $card = $board->cards[1];
        $this->assertSame(['docs/E05.md', 'E05 — API', 'review', true], [
            $card->key, $card->title, $card->status->value, $card->isNew,
        ]);
        $this->assertSame([0, 0, 0], [$card->total, $card->done, $card->review]);
        $this->assertSame([true, true], array_column($card->tasks, 'new'));
        $this->assertSame([$pr], $card->pullRequests);
        $this->assertSame('https://github.com/o/r/blob/cafe/docs/E05.md', $card->url);
        $this->assertFalse($board->cards[0]->isNew);
        $this->assertSame(['todo' => 1, 'in_progress' => 0, 'review' => 1, 'done' => 0], $board->summary()['columns']);
        $this->assertSame(1, $board->summary()['total']);
    }

    public function test_section_created_by_a_pr_is_a_new_card_when_grouping_by_section(): void
    {
        $pr = new PullRequest(2, 'B', 'u', false, 'abc');
        $board = $this->build(
            ['plan.md' => "## A\n- [ ] a"],
            ['plan.md' => [[$pr, "## A\n- [ ] a\n## B\n- [ ] b"]]],
            GroupBy::Section,
        );

        $this->assertSame(['plan.md#a', 'plan.md#b'], array_map(fn ($c) => $c->key, $board->cards));
        $this->assertSame(['todo', 'review'], array_map(fn ($c) => $c->status->value, $board->cards));
        $this->assertSame([], $board->cards[0]->pullRequests);
        $this->assertStringEndsWith('/blob/abc/plan.md#b', $board->cards[1]->url);
    }

    public function test_task_checked_in_a_branch_without_pr_is_in_progress_in_that_branch(): void
    {
        $branch = new Branch('feature/b', 'h1', new \DateTimeImmutable('2026-12-01'));
        $board = $this->build(
            ['plan.md' => "- [ ] a\n- [ ] b"],
            [],
            GroupBy::File,
            ['plan.md' => [[$branch, "- [ ] a\n- [x] b"]]],
        );

        $card = $board->cards[0];
        $this->assertSame(['pending', 'branch'], array_map(fn ($t) => $t['state']->value, $card->tasks));
        $this->assertSame(['feature/b'], $card->tasks[1]['branches']);
        $this->assertSame([2, 0, 0, 1], [$card->total, $card->done, $card->review, $card->branch]);
        $this->assertSame('in_progress', $card->status->value);
        $this->assertSame([$branch], $card->branches);
        $this->assertSame([], $card->pullRequests);
        $this->assertSame(1, $board->summary()['branch']);
    }

    public function test_review_wins_over_branch_and_branches_add_no_new_tasks(): void
    {
        $pr = new PullRequest(1, 'x', 'u', false, 'abc');
        $board = $this->build(
            ['plan.md' => '- [ ] a'],
            ['plan.md' => [[$pr, '- [x] a']]],
            GroupBy::File,
            ['plan.md' => [[new Branch('wip', 'h'), "- [x] a\n- [x] solo en la rama"]]],
        );

        $card = $board->cards[0];
        $this->assertSame(['a'], array_column($card->tasks, 'text'));
        $this->assertSame('review', $card->tasks[0]['state']->value);
        $this->assertSame([], $card->tasks[0]['branches']);
        $this->assertSame([], $card->branches);
        $this->assertSame('review', $card->status->value);
    }

    public function test_branch_does_not_move_a_finished_card(): void
    {
        $board = $this->build(
            ['plan.md' => '- [x] a'],
            [],
            GroupBy::File,
            ['plan.md' => [[new Branch('wip', 'h'), '- [x] a']]],
        );

        $this->assertSame('done', $board->cards[0]->status->value);
        $this->assertSame([], $board->cards[0]->branches);
    }

    /**
     * @param array<string, string> $files
     * @param array<string, list<array{PullRequest, string}>> $prFiles
     * @param array<string, list<array{Branch, string}>> $branchFiles
     */
    private function build(
        array $files,
        array $prFiles = [],
        GroupBy $groupBy = GroupBy::File,
        array $branchFiles = [],
    ): \App\Domain\Model\Board {
        $documents = [];
        foreach ($files as $path => $markdown) {
            $documents[] = $this->parser->parse($path, $markdown);
        }
        $versions = [];
        foreach ($prFiles as $path => $list) {
            foreach ($list as [$pr, $markdown]) {
                $versions[$path][] = ['pr' => $pr, 'document' => $this->parser->parse($path, $markdown)];
            }
        }

        $branchVersions = [];
        foreach ($branchFiles as $path => $list) {
            foreach ($list as [$branch, $markdown]) {
                $branchVersions[$path][] = ['branch' => $branch, 'document' => $this->parser->parse($path, $markdown)];
            }
        }

        return (new BoardBuilder())->build(
            'https://github.com/o/r',
            'main',
            $documents,
            $versions,
            new \DateTimeImmutable(),
            $groupBy,
            $branchVersions,
        );
    }
}
