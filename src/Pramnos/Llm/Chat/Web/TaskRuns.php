<?php

declare(strict_types=1);

namespace Pramnos\Llm\Chat\Web;

/**
 * The runs of a scheduled question ({@see \Pramnos\Llm\Chat\Routines}, kind ask) in the
 * conversation they are answered into, as the conversation page draws them: the latest run open,
 * with what the person said around the runs, and the runs before it folded behind "Previous
 * reports (N)", each opened on its own. What the model is sent is not touched: this is drawing.
 *
 * A run is the question a run asks — `Scheduled task "<title>", run on <day>:` — and the answers
 * after it, up to the next thing the person says. That question is the model's, not the person's:
 * it is drawn as a small label, "Scheduled run · <when>", rather than as something they said.
 */
final class TaskRuns
{
    /** The question every run of a scheduled ask begins with. */
    private const QUESTION = '/^Scheduled task "(.+?)", run on ([^:\n]+):/u';

    /**
     * HTML to put around each message, by its index in `$messages`: `before` its `<article>`,
     * `after` it. Nothing for a conversation without runs.
     *
     * @param list<array<string, mixed>> $messages As Conversations::find() answers them
     * @param int                        $target   A message to open at (`?m=`): its run stays unfolded
     * @param string                     $convert  Where "Turn into a report" leads, the words to ask
     *                                             added at the end; '' leaves it out
     * @param string                     $class    The class of that link
     * @return array<int, array{before: string, after: string, question?: string}> `question`: what to draw in place
     *                                                                         of a run's question to the model
     */
    public static function marks(array $messages, int $target = 0, string $convert = '', string $class = ''): array
    {
        $messages = array_values($messages);
        $runs     = [];
        foreach ($messages as $i => $m) {
            if (($m['role'] ?? '') === 'user') {
                $runs[] = preg_match(self::QUESTION, (string) ($m['content'] ?? ''), $q) === 1
                    ? ['from' => $i, 'to' => $i, 'title' => $q[1], 'day' => trim($q[2]), 'at' => Stamp::iso((string) ($m['created_at'] ?? '')), 'target' => false]
                    : null;
            }
            $last = array_key_last($runs);
            if ($last !== null && $runs[$last] !== null) {
                $runs[$last]['to']      = $i;
                $runs[$last]['target'] = $runs[$last]['target'] || (int) ($m['message_id'] ?? 0) === $target;
            }
        }
        $runs = array_values(array_filter($runs));
        if ($runs === []) {
            return [];
        }

        $e      = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $marks  = [];
        $add    = static function (int $i, string $where, string $html) use (&$marks): void {
            $marks[$i] ??= ['before' => '', 'after' => ''];
            $marks[$i][$where] .= $html;
        };
        $latest = count($runs) - 1;
        // Folded: every run but the latest and the one asked for.
        $folded = array_map(static fn (array $r, int $k): bool => $k !== $latest && !$r['target'], $runs, array_keys($runs));

        foreach ($runs as $k => $run) {
            // When it ran, on the reader's clock and in their language (pf-chat.js), not the
            // English day the question to the model carries; that day only where there is no time.
            $when = $run['at'] === '' ? $e($run['day'])
                : '<time datetime="' . $e($run['at']) . '" data-pf-chat-time>' . $e(Stamp::text($run['at'])) . '</time>';
            // The question to the model is not the person's: a small label in its place.
            $marks[$run['from']] ??= ['before' => '', 'after' => ''];
            $marks[$run['from']]['question'] = '<p class="pf-chat-run-label" style="margin:0 0 8px;text-align:center;font-size:.85em;opacity:.7">'
                . $e(t('Scheduled run')) . ' · ' . $when . '</p>';
            if ($convert !== '' && ($messages[$run['to']]['role'] ?? '') === 'assistant') {
                $ask = sprintf(t('Turn the scheduled task "%s" into a report: rewrite its question so that it stands on its own, and make it a report.'), $run['title']);
                $add($run['to'], 'after', '<p class="pf-chat-run-convert" style="margin:-8px 0 16px"><a class="' . $e($class) . '" href="'
                    . $e($convert . rawurlencode($ask)) . '">' . $e(t('Turn into a report')) . '</a></p>');
            }
            if (!$folded[$k]) {
                continue;
            }
            // A group of runs one after another, with nothing said between them.
            $opens  = $k === 0 || !$folded[$k - 1] || $runs[$k - 1]['to'] + 1 !== $run['from'];
            $closes = $k === $latest || !$folded[$k + 1] || $run['to'] + 1 !== $runs[$k + 1]['from'];
            if ($opens) {
                $count = 1;
                for ($j = $k + 1; $j <= $latest && $folded[$j] && $runs[$j - 1]['to'] + 1 === $runs[$j]['from']; $j++) {
                    $count++;
                }
                $add($run['from'], 'before', '<details class="pf-chat-runs" style="margin-bottom:16px"><summary>' . $e(sprintf(t('Previous reports (%d)'), $count)) . '</summary>');
            }
            $add($run['from'], 'before', '<details class="pf-chat-run" style="margin:8px 0 8px 1rem"><summary>' . $when . '</summary>');
            $add($run['to'], 'after', '</details>' . ($closes ? '</details>' : ''));
        }

        return $marks;
    }
}
