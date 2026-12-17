<?php

declare(strict_types=1);

namespace Pramnos\Tests\Unit\Llm;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Pramnos\Llm\Figures;

/**
 * An answer's numbers against what its numeric tools returned: what follows from the figures
 * passes, what does not is named — the check that keeps a reporting answer from inventing one.
 */
#[CoversClass(Figures::class)]
class FiguresTest extends TestCase
{
    /** The report behind the failure this exists for: renewals and checkouts by reason. */
    private const REPORT = '{"renewals":[75,8,1],"checkouts":[75,29,2,1]}';

    /**
     * The report's own case: 41 is no value, total, sum or difference of it, so it is named; the
     * totals the report adds up to — and their sum — are borne out.
     */
    public function testANumberNoFigureMakesIsNamed(): void
    {
        // Arrange
        $invented = '41 attempts — 40 network and 1 card. 41 if we count only the card.';
        $honest   = '84 renewals and 107 checkouts failed, 191 in all; 75 of the renewals were the card.';

        // Act
        $named = Figures::untraced($invented, [self::REPORT]);
        $none  = Figures::untraced($honest, [self::REPORT]);

        // Assert
        $this->assertSame(['41', '40'], $named, '1 is in the report; 41 and 40 are not, each named once');
        $this->assertSame([], $none);
    }

    /**
     * Written as people write them: Greek and English separators, decimals to their precision, a
     * percentage as a share or a change, a round hundred approximately; not dates, times, years,
     * a list's numbering or what the question said.
     */
    public function testNumbersAsPeopleWriteThem(): void
    {
        // Arrange — rows: a column's total is a figure too
        $rows   = '[{"day":"2026-11-01","revenue":1234.56,"orders":75},{"day":"2026-11-02","revenue":1000,"orders":25}]';
        $answer = "1. Revenue was 2.234,56 € (2,234.56), 1.234,6 on the 1st, about 1,200.\n"
            . "2. Orders: 100, 75% on 1/11 at 09:30; down 66.7% the next day, in 2026. Top 5 as asked.";

        // Act
        $untraced = Figures::untraced($answer, [$rows], 'the top 5 days');
        $off      = Figures::untraced('Revenue 1.234,7 and about 1.800.', [$rows]);
        $text     = Figures::untraced('12 open, 3 late, 15 in all, 9 more.', ['open: 12, late: 3']);

        // Assert
        $this->assertSame([], $untraced, 'every one of them follows from the rows');
        $this->assertSame(['1.234,7', '1.800'], $off, 'a decimal written is held to its precision; 1,800 is not about anything here');
        $this->assertSame([], $text, 'a text result read by its numbers: 15 their sum, 9 their difference');
    }

    /**
     * A markdown table — one `\n` per row, never two, never a `\n` followed by a space —
     * reported in production as one giant "sentence" under the old splitter: `(?<=[.!?\n])\s+`
     * needs a whitespace character AFTER the boundary it matches, and a single bare `\n`
     * straight into the next line's first letter has none, so nothing ever split there. The
     * header row's own words ("Περιοχή", "Κατάσταση") then rode along into whatever data row's
     * traced number gated the check, and were flagged as fabricated names. A bare `\n` must be
     * its own boundary.
     */
    public function testAMarkdownTableRowIsItsOwnSentenceNotOneBlobWithTheHeader(): void
    {
        // Arrange — header row's words are real column labels, not area names
        $results = ['{"locationid":5,"requests":41}', '{"areas":["Βέροια"]}'];
        $table   = "| Περιοχή | Κατάσταση |\n| Βέροια | 41 |";

        // Act
        $untraced = Figures::untraced($table, $results);

        // Assert — "Περιοχή" and "Κατάσταση" are on a DIFFERENT line than the traced 41,
        // so the gate never reaches them once the table's rows are split correctly
        $this->assertSame([], $untraced);
    }

    /**
     * The failure this exists for: a count that genuinely traces (41), sitting beside a name a
     * failed join never fetched, so the model invented one. The area name DID come back for
     * other rows — the results carry "Βέροια" and "Λάρισα" as plain strings — just not for this
     * one, and "Αθήνα" is nowhere among them.
     */
    public function testATracedCountBesideAnInventedNameIsNamedToo(): void
    {
        // Arrange
        $results = ['{"locationid":5,"requests":41}', '{"areas":["Βέροια","Λάρισα"]}'];

        // Act
        $untraced = Figures::untraced('Στην Αθήνα καταγράφηκαν 41 αιτήματα.', $results);

        // Assert — 41 itself traces (it is the "requests" value); "Αθήνα" does not
        $this->assertSame(['Αθήνα'], $untraced);
    }

    /**
     * The real area name, written in a different grammatical case than the results hold it in
     * ("Βεροίας", genitive, against "Βέροια" in the results) — Greek declension, not a different
     * place. Must not be flagged: a correct answer should never trigger a "figures" correction.
     */
    public function testACorrectNameInADifferentGrammaticalCaseIsNotFlagged(): void
    {
        // Arrange
        $results = ['{"locationid":5,"requests":41}', '{"areas":["Βέροια","Λάρισα"]}'];

        // Act
        $untraced = Figures::untraced('Στης Βεροίας καταγράφηκαν 41 αιτήματα.', $results);

        // Assert
        $this->assertSame([], $untraced);
    }

    /**
     * A sentence's own opening capital is not a name — "Overall, …" style prose beside a number
     * that happens to trace must not be flagged just because nothing in the results matches an
     * ordinary narrative word.
     */
    public function testASentencesOwnOpeningWordIsNotTakenForAName(): void
    {
        // Arrange — "Overall" opens the sentence; nothing here claims it is a place or a person
        $results = ['{"locationid":5,"requests":41}', '{"areas":["Βέροια"]}'];

        // Act
        $untraced = Figures::untraced('Overall, 41 requests were logged.', $results);

        // Assert
        $this->assertSame([], $untraced);
    }

    /**
     * No string anywhere in the results — a tool that answers with pure numbers, the ordinary
     * case this check is gated to stay out of. A capitalized word in the prose is never checked
     * against nothing: only the number itself is, same as before this existed.
     */
    public function testNoNameIsCheckedWhenTheResultsCarryNoStringAtAll(): void
    {
        // Act — same report as the file's own fixture; "Αθήνα" here names nothing a tool returned
        $untraced = Figures::untraced('84 renewals and 107 checkouts failed in Αθήνα, 191 in all.', [self::REPORT]);

        // Assert
        $this->assertSame([], $untraced);
    }

    /**
     * A sentence with no traced number in it never has its names checked at all — the gate
     * this whole check sits behind. "Αθήνα" here is in neither the results nor the question,
     * but its OWN sentence never claims a figure, so it is left alone; only the second
     * sentence, which does trace a number, gets its name checked.
     */
    public function testASentenceWithNoTracedNumberNeverChecksItsNames(): void
    {
        // Arrange
        $results = ['{"locationid":5,"requests":41}', '{"areas":["Λάρισα"]}'];

        // Act
        $untraced = Figures::untraced(
            'Η Αθήνα λειτουργεί κανονικά. Στη Λάρισα καταγράφηκαν 41 αιτήματα.',
            $results
        );

        // Assert — "Λάρισα" is a known string so it passes too; nothing is named
        $this->assertSame([], $untraced);
    }

    /**
     * A year does not count as a traced number for this gate either — same rule the plain
     * number check already follows. A sentence whose only number is a year never gates a
     * name check on it, even where the name is otherwise unverifiable.
     */
    public function testAYearAloneNeverGatesTheNameCheck(): void
    {
        // Arrange
        $results = ['{"locationid":5,"requests":41}', '{"areas":["Λάρισα"]}'];

        // Act — "Αθήνα" sits beside only a year, 2026, which traces nothing
        $untraced = Figures::untraced('Το 2026 στην Αθήνα δεν καταγράφηκαν αιτήματα.', $results);

        // Assert — the sentence traces no number, so "Αθήνα" is never checked
        $this->assertSame([], $untraced);
    }

    /**
     * A name the question itself named is not a hallucination for repeating it back — even
     * though it is not one of the results' own strings either (the gate below only cares
     * whether there is a string worth comparing against at all, not whether this one matches).
     */
    public function testANameTheQuestionAlreadyNamedIsNotFlagged(): void
    {
        // Arrange — some other area's name is in the results, "Αθήνα" is not — only $asked has it
        $results = ['{"locationid":5,"requests":41}', '{"areas":["Λάρισα"]}'];

        // Act
        $untraced = Figures::untraced(
            'Στην Αθήνα καταγράφηκαν 41 αιτήματα.',
            $results,
            'Πόσα αιτήματα είχε η Αθήνα;'
        );

        // Assert
        $this->assertSame([], $untraced);
    }

    /**
     * Where the flag comes from: an MCP tool that says `numeric()`, through `Tools::fromMcp()` and
     * `ToolRegistry::registerMcp()`, and a tool registered with `'numeric' => true` — each handed
     * to the client marked; a tool that says nothing is not.
     */
    public function testTheToolSaysItAnswersWithFigures(): void
    {
        // Arrange
        $report = new class implements \Pramnos\Mcp\McpToolInterface {
            public function name(): string { return 'report'; }
            public function description(): string { return ''; }
            public function inputSchema(): array { return []; }
            public function execute(array $input): mixed { return [1, 2]; }
            /** It answers with figures. */
            public function numeric(): bool { return true; }
        };
        $plain = new class implements \Pramnos\Mcp\McpToolInterface {
            public function name(): string { return 'plain'; }
            public function description(): string { return ''; }
            public function inputSchema(): array { return []; }
            public function execute(array $input): mixed { return 'x'; }
        };

        // Act
        $mcp      = \Pramnos\Llm\Tools::fromMcp([$report, $plain]);
        $registry = (new \Pramnos\Llm\ToolRegistry())->registerMcp($report)->registerMcp($plain)
            ->register('count', static fn (): int => 3, ['numeric' => true])->tools();

        // Assert
        $this->assertTrue($mcp['report']['numeric']);
        $this->assertArrayNotHasKey('numeric', $mcp['plain']);
        $this->assertTrue($registry['report']['numeric']);
        $this->assertTrue($registry['count']['numeric']);
        $this->assertArrayNotHasKey('numeric', $registry['plain']);
    }

    /**
     * FW-571: a count that rightly sums three of a report's four rows passes on its own — it is,
     * by itself, a number some subset of the count column sums to — and so does an amount that
     * only sums two of those same three rows, each checked against its own column with no idea
     * which rows the other meant. Held to each other, the short amount is named; the matching one
     * is not.
     */
    public function testACountAndItsAmountAreHeldToTheSameRows(): void
    {
        // Arrange — first, first_pillar and repeat are "new"; renewal is not and stays out of both sums
        $report = '[{"type":"first","count":6,"amount":300.00},{"type":"first_pillar","count":3,"amount":223.20},'
            . '{"type":"repeat","count":5,"amount":118.00},{"type":"renewal","count":2,"amount":999.00}]';
        // 6+3+5 = 14 new payments; their amounts are 300+223.20+118 = 641.20, not 523.20 (300+223.20 alone)
        $short  = '14 νέες πληρωμές, συνολικά 523,20 €.';
        $whole  = '14 νέες πληρωμές, συνολικά 641,20 €.';

        // Act
        $named = Figures::untraced($short, [$report]);
        $none  = Figures::untraced($whole, [$report]);

        // Assert
        $this->assertSame(['523,20'], $named, '14 sums first+first_pillar+repeat; 523,20 sums only two of those three');
        $this->assertSame([], $none, '641,20 sums the same three rows 14 does');
    }

    /**
     * FW-632: one sentence listing several categories, each with its count and its amount
     * ("parents 18 / €667,10, professionals 25 / €506,00"), is several pairs, not one. A column
     * said again starts the next pair, so the professionals' amount is held to their own count and
     * not to the parents' — while a count and an amount of different rows said together are
     * still named, as FW-571 has it.
     */
    public function testASentenceListingSeveralCategoriesHoldsEachPairToItsOwnRow(): void
    {
        // Arrange — three rows by customer, each a count, an amount, and the amount without VAT
        $report = '[{"type":"parents","count":18,"revenue":667.10,"net":537.98},{"type":"pros","count":25,"revenue":506,"net":408.06},'
            . '{"type":"firms","count":3,"revenue":641,"net":516.94}]';
        $listed = 'Χθες: γονείς 18 πληρωμές / €667,10 (€537,98 χωρίς ΦΠΑ), επαγγελματίες 25 / €506,00 (€408,06), εταιρείες 3 / €641,00.';
        $mixed  = 'Χθες: επαγγελματίες 25 / €667,10.';

        // Act
        $clean = Figures::untraced($listed, [$report]);
        $named = Figures::untraced($mixed, [$report]);

        // Assert
        $this->assertSame([], $clean, 'each category\'s count and amounts are the same row');
        $this->assertSame(['667,10'], $named, 'the professionals\' count beside the parents\' amount');
    }

    /**
     * FW-632: what the answer worked out from its own traced numbers is traced too — a difference
     * and a percentage of two of them, and a table's total row of the rows above it — even where a
     * report read so much that every pair of every result is past checking (PAIRS). A number
     * that follows from nothing is still named.
     */
    public function testWhatAnAnswerWorksOutFromItsOwnFiguresIsTraced(): void
    {
        // Arrange — 500 figures besides the two months, so pairs over all of them are not checked
        $report  = json_encode(['noise' => range(100001, 100500), 'this_month' => 20666.80, 'last_year' => 17769.20, 'a' => 191.10, 'b' => 49, 'c' => 29]);
        $derived = "Month to date: €20.666,80 against €17.769,20: up €2.897,60 (+16,3%).\n\n"
            . "| Package | Revenue |\n|---|---|\n| One | €191,10 |\n| Two | €49,00 |\n| Three | €29,00 |\n| **Total** | **€269,10** |";
        $made    = 'Up €2.111,11 on the month.';

        // Act
        $clean = Figures::untraced($derived, [(string) $report]);
        $named = Figures::untraced($made, [(string) $report]);

        // Assert
        $this->assertSame([], $clean, 'a difference, a percentage and a column total of traced numbers');
        $this->assertSame(['2.111,11'], $named);
    }

    /**
     * FW-632: an ordinary capitalized word is not a name the tools were meant to return — a table
     * cell's label ("Γονείς", "Σύνολο"), a sentence's first word behind markdown ("**Χθες",
     * "- **Επιστροφές"), and a day or a month in any of its endings ("Τρίτης"). A name that
     * stands beside a traced number and matches nothing returned is still named.
     */
    public function testLabelsDaysAndMarkdownAreNotTakenForNames(): void
    {
        // Arrange — the result carries strings, so the name check is on
        $report = '{"rows":[{"area":"Athens","count":43}]}';
        $labels = "**Χθες, Τρίτη 15/12: 43 πληρωμές, όπως της Τρίτης.**\n| Γονείς | 43 |\n| **Σύνολο** | 43 |\n- **Επιστροφές** 43.";
        $joined = 'Στη Βέροια 43 πληρωμές.';

        // Act
        $clean = Figures::untraced($labels, [$report]);
        $named = Figures::untraced($joined, [$report]);

        // Assert
        $this->assertSame([], $clean);
        $this->assertSame(['Βέροια'], $named, 'a real count with a name no result carries');
    }

    /**
     * FW-635: numbering, dates and labels are not figures — a section's number behind markdown
     * ("**1.", "### 2)"), a range of days ("1–15/12"), a date in a table's cell, and a chart's
     * labels, years among them. A chart's data values are figures, and a wrong one is still named.
     */
    public function testNumberingDatesAndChartLabelsAreNotFigures(): void
    {
        // Arrange
        $report = '{"bookings":[43,50]}';
        $text   = "**1. Yesterday**\n### 2) The days\n\nFor 1–15/12: 43.\n\n| Day | Bookings |\n|---|---|\n| Τρίτη 15/12/2026 | 43 |\n| 8/12 | 50 |\n\n"
            . "```chart\n{\"type\":\"bar\",\"labels\":[2025,\"2026\",\"15/12\"],\"series\":[{\"name\":\"2026\",\"data\":[43,50]}]}\n```";
        $wrong  = "```chart\n{\"type\":\"bar\",\"labels\":[2025,2026],\"series\":[{\"name\":\"2026\",\"data\":[43,61]}]}\n```";

        // Act
        $clean = Figures::untraced($text, [$report]);
        $named = Figures::untraced($wrong, [$report]);

        // Assert
        $this->assertSame([], $clean);
        $this->assertSame(['61'], $named, 'a chart\'s data value is a figure');
    }

    /**
     * FW-573: a chart's data, written as a compact JSON array with no spaces after its commas
     * ("data":[4676,2111,...]), has no thousands-grouping marks at all to tell its elements
     * apart — the prose number regex, built for how people write a number by hand, glued eight
     * of them into one bogus figure and named it, even though every one of them was a real
     * value the tool returned. Read as JSON instead, each element traces on its own, and a
     * genuinely wrong one inside the same block is still caught.
     */
    public function testAFencedChartsOwnNumbersAreReadAsJsonNotProse(): void
    {
        // Arrange — the chart repeats the report's own figures; one is changed to a real typo
        $report  = '{"before":[4676,2111,658],"after":[9289,558,474]}';
        $honest  = "Here you go:\n```chart\n{\"data\":[4676,2111,658,9289,558,474]}\n```\n";
        $invented = "Here you go:\n```chart\n{\"data\":[4676,2111,658,9289,558,999]}\n```\n";

        // Act
        $clean = Figures::untraced($honest, [$report]);
        $wrong = Figures::untraced($invented, [$report]);

        // Assert
        $this->assertSame([], $clean, 'every element is a real value from the report, read as JSON');
        $this->assertSame(['999'], $wrong, '474 became 999; the other five still trace on their own');
    }

    /**
     * FW-527: the same comma-gluing as the chart block (FW-573), reported again in a markdown
     * table cell this time — a cell that is nothing but "4676,2111,658,559,474" has no
     * thousands-grouping marks to tell its five values apart from one. Each is read on its own
     * instead, a genuinely wrong one among them still caught; left alone where every group after
     * the first happens to be exactly 3 digits, since that is indistinguishable from one real
     * grouped number without more context.
     */
    public function testATableCellsBareNumberListIsReadOneAtATimeNotAsOneNumber(): void
    {
        // Arrange
        $report = '{"values":[4676,2111,658,559,474]}';
        $honest = "| Region | Values |\n| A | 4676,2111,658,559,474 |";
        $wrong  = "| Region | Values |\n| A | 4676,2111,658,559,999 |";
        // Every group after the first is exactly 3 digits — as honestly a big grouped number as
        // it is a list, so left to the ordinary check rather than risk splitting a real one apart.
        $ambiguous = "| Region | Values |\n| A | 100,200,300 |";

        // Act
        $clean    = Figures::untraced($honest, [$report]);
        $named    = Figures::untraced($wrong, [$report]);
        $left     = Figures::untraced($ambiguous, ['{}']);

        // Assert
        $this->assertSame([], $clean, 'every one of the five values is real, read on its own');
        $this->assertSame(['999'], $named, '474 became 999; the other four still trace on their own');
        $this->assertSame(['100,200,300'], $left, 'ambiguous (100,200,300 could be one number); left to the ordinary check');
    }

    /**
     * A fenced block that is not JSON (a SQL snippet, say) is not blanked out along with the
     * JSON ones — its own numbers still go through the ordinary prose check, same as if there
     * were no fence around them at all.
     */
    public function testANonJsonFencedBlockIsStillCheckedByTheOrdinaryCheck(): void
    {
        // Arrange
        $answer = "```sql\nSELECT * FROM t WHERE id = 41\n```";

        // Act
        $untraced = Figures::untraced($answer, ['{"id":41}']);
        $named    = Figures::untraced("```sql\nSELECT * FROM t WHERE id = 99\n```", ['{"id":41}']);

        // Assert
        $this->assertSame([], $untraced, '41 is a real figure, still checked despite the fence');
        $this->assertSame(['99'], $named, 'a made-up id inside a non-JSON fence is still named');
    }

    /**
     * FW-636: past PAIRS figures (a report that read forty times) a sum or difference of two of
     * them is looked up by value rather than not checked at all — 202,20 is 1.375,30 − 1.173,10,
     * written in a line of its own, and was sent back as invented.
     */
    public function testADifferenceOfTwoOfManyFiguresIsTraced(): void
    {
        // Arrange — 500 figures, two of them the operands
        $rows = array_map(static fn (int $i): array => ['n' => 10000 + $i * 7], range(1, 498));
        $rows[] = ['net' => 1375.30];
        $rows[] = ['net' => 1173.10];
        $result = json_encode($rows);

        // Act
        $difference = Figures::untraced('Η διαφορά είναι 202,20 €.', [$result]);
        $sum        = Figures::untraced('Μαζί 2.548,40 €.', [$result]);
        $invented   = Figures::untraced('Η διαφορά είναι 203,20 €.', [$result]);

        // Assert
        $this->assertSame([], $difference);
        $this->assertSame([], $sum);
        $this->assertSame(['203,20'], $invented, 'a value no pair makes is still named');
    }

    /**
     * FW-642: a table's total row that its own rows do not add up to is named — 154 over rows of
     * 138, 14 and 1 — even though the results bear it out as a sum of two figures (153 + 1): with
     * many figures nearly any number is one. A group's total above its rows, a total below them,
     * and a last total that is the groups' totals or every row are each held; the right table
     * names nothing.
     */
    public function testATotalRowItsRowsDoNotAddUpToIsNamed(): void
    {
        // Arrange — the report's table: group totals above their rows, then the grand total
        $result = json_encode(['parents' => ['count' => 153, 'amount' => 8747.85], 'package' => ['count' => 1, 'amount' => 145.0],
            'rows' => [[138, 7900.0], [14, 702.85], [1, 145.0], [137, 5000.0], [1, 10.0], [66, 2000.0], [3, 90.0], [360, 0]]]);
        $table = static fn (int $parents, string $amount, int $all): string => "| Ομάδα | Πληρωμές | Ποσό |\n|---|---|---|\n"
            . "| **Γονείς** (σύνολο) | {$parents} | €{$amount} |\n| Premium | 138 | €7.900,00 |\n| Fast Track | 14 | €702,85 |\n| Πακέτο | 1 | €145,00 |\n"
            . "| **Επαγγελματίες** (σύνολο) | 138 | €5.010,00 |\n| PRO | 137 | €5.000,00 |\n| PRO-10 | 1 | €10,00 |\n"
            . "| **Διπλοί** (σύνολο) | 66 | €2.000,00 |\n| Annual | 66 | €2.000,00 |\n"
            . "| **Ιδρύματα** (σύνολο) | 3 | €90,00 |\n| Basic | 3 | €90,00 |\n"
            . "| **Άθροισμα όλων** | {$all} | |\n";

        // Act
        $wrong = Figures::untraced($table(154, '8.892,85', 360), [$result]);
        $right = Figures::untraced($table(153, '8.747,85', 360), [$result]);
        $below = Figures::untraced("| Χώρα | Πληρωμές |\n|---|---|\n| Ελλάδα | 138 |\n| Κύπρος | 15 |\n| Total | 153 |\n| Συνολικά | 152 |\n", [$result]);
        $alone = Figures::untraced("| | Πληρωμές |\n|---|---|\n| Σύνολο | 153 |\n", [$result]);

        // Assert
        // The grand total, 360, is what every row adds up to: one way it groups its rows holds, so
        // it is right — only the parents' total that counted the package twice is wrong.
        $this->assertSame(['154', '8.892,85'], $wrong, 'the group total and its amount');
        $this->assertSame([], $right);
        $this->assertSame(['152'], $below, 'a total below its rows holds; a second one that does not is named');
        $this->assertSame([], $alone, 'a total with no rows to total is not checked');
    }
}
