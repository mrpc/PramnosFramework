---
use_cases:
  - Scheduling a question to a model every morning, as its owner
  - Sending an organisation a scheduled AI report its members subscribe to, by email too
  - Seeing what each scheduled AI task or report costs
  - Handing a leaving member's scheduled AI tasks to someone else
  - Turning a scheduled question into a report, or a report back into a question
---

# Scheduled tasks: questions, reminders, reports

Part of the [language-model guide](Pramnos_LLM_Guide.md).

`Chat\Routines` keeps every scheduled AI task in `pramnos.ai_routines`. There are three kinds:

- **`ask`**, a question asked again into its owner's conversation;
- **`reminder`**, the owner's own words sent back as a notification with no model asked, so it
  costs nothing;
- **`report`**, asked without a conversation, with read-only tools, kept as a run and sent to its
  readers — see [Shared reports](#shared-reports).

```php
$tasks = new \Pramnos\Llm\Chat\Routines(new \Pramnos\Llm\Chat\Conversations(\Pramnos\Llm\Chat\Chat::assistant()));
$tasks->create($scope, ['title' => 'Morning', 'prompt' => 'What should I know today?', 'cadence' => 'daily', 'at' => '08:00']);
$tasks->create($scope, ['kind' => 'reminder', 'title' => 'Invoice', 'prompt' => 'Send the invoice to Acme',
    'cadence' => 'once', 'in_minutes' => 60, 'conversation_id' => $asked]);
$tasks->create($scope, ['title' => 'Board pack', 'prompt' => '…', 'cadence' => 'monthly_weekday', 'nth' => 2, 'day' => 2, 'at' => '09:00']);
```

**Ask or report.** Both run with their prompt alone. They differ in where the result goes. An
ask's runs are answered *into the conversation it was asked in* ("send me this every day", "the
table above, each Monday"), and its owner corrects it there. A report stands on its own: a page for
each run, which can be shared. The
`schedule_task` tool describes the two this way, and tells the model to ask when it is not clear
which one is wanted. `update($scope, $id, ['kind' => 'report', 'prompt' => …])` turns an ask into a
report, and `['kind' => 'ask']` turns it back. A reminder is neither, and a shared report has
readers, so it does not become one person's question. An ask made without a conversation, or whose conversation its owner
deleted, starts one at its next run, called by the task's title
(`Conversations::titled()`) rather than by the run's question.

**How the conversation page draws the runs.** In an ask's conversation (`chat/chat.tpl.php`, every
theme, by way of `Chat\Web\TaskRuns::marks()`):

- A run's question is the model's, not the person's, so it is drawn as a small label,
  "Scheduled run · <when>", and not as something the person said. The time is a
  `<time data-pf-chat-time>` that `pf-chat.js` shows in the reader's time zone and language, and it
  also names each folded run. The question the model is sent stays in English.
- The latest run is open, and so is what the person said between runs.
- Older runs back to back are folded behind "Previous reports (N)", and each opens on its own.
- `?m=` keeps its run unfolded, and the browser scrolls to it (`.pf-chat-message:target` in
  `components.css`).
- Under each run's answer, "Turn into a report" opens the page with that request already typed
  in the composer (`?q=`). The model then rewrites the prompt and changes the kind.

This changes only how the page looks: the model is sent the same turns as before. A report's own
page goes the other way: its link opens the run as a conversation of the reader's
(`continueRun()`).

**Cadences:**

| Cadence | When |
|---|---|
| `daily` | Every day at `at` |
| `weekdays` | Monday to Friday at `at` |
| `weekly` | Every week, on `day` 1 (Monday) to 7 (Sunday) |
| `monthly` | Every month, on `day` 1 to 28 |
| `monthly_weekday` | The `nth` (1–4, or 5 for the last) `day` of the month: the second Tuesday, the last Friday |
| `once` | At `run_at` (`YYYY-MM-DD HH:MM`), or `in_minutes` from now |

Times are on the task's clock, its `timezone`. A `run_at` is read on the asker's clock, and one
that has passed is refused. A template in `chat.routine_templates` fills in what a request leaves
out. `mine()`, `find()`, `setActive()` and `delete()` act within a person's scope. `runs($id)` is
a task's history: each run's outcome, content, cost and conversation, newest first.

**What the model can do.** In a conversation, never in a scheduled run (a task that schedules
tasks has no end), the model has these tools:

| Tool | What it does |
|---|---|
| `schedule_task` | A question asked again, or a reminder ("remind me in an hour about X": `cadence` `once`, `in_minutes` 60), linked to the conversation it was asked in, a first question's too, once that conversation exists (`Routines::linkMade()`). `kind` is required, and a call without it is refused: a model that left it out once turned a reminder into a question that cost a call |
| `update_scheduled_task` | Change one by id: its words, time or cadence, its `kind` (an ask into a report or back), or pause and resume it. A report is written without the conversation, so the tool's description asks for a prompt that stands on its own with the change |
| `list_scheduled_tasks` | This person's tasks, with when each runs next and any that stopped and why |
| `cancel_scheduled_task` | Delete one by id |
| `task_runs` | Past runs of one of this person's own tasks or reports, newest first, each with its own answer — so "compare the latest report with last week's" is read straight from history rather than a file. `limit` caps how many, 5 by default, 20 at most. Refused for a routine that is not theirs |
| `list_reports` | The shared reports here this person may receive, and whether they do |
| `subscribe_report`, `unsubscribe_report` | Receive a shared report by id, or stop. `email: true` sends the report itself by email too ("send it to me by email"); asked again, it turns email on or off on the existing subscription |

These tools sit in the `tasks` skill, except `schedule_task` and `list_scheduled_tasks` on the
conversation page (`chat`). There they are always offered: a person who says "remind me at ten, I have a meeting" should not
depend on the model opening a skill first. Without it, the model reaches for `set_busy`, which
sends nothing. **A promised reminder must be scheduled.** An answer that says "I'll remind you"
or «θα σου θυμίσω», while no `schedule_task` was called, is sent back once
(`Routines::unkept()`, after the assistant's own `verify()`). The model then schedules the
reminder, or says plainly that none was set. An answer that says something was done in words
no pattern reads, such as «Κανονίστηκε», is caught by the claim check
([Conversations guide](Pramnos_LLM_Conversations_Guide.md#an-answer-that-says-it-was-done-when-nothing-did-it)).

**What is scheduled is known.** On the conversation page, zone 3 lists the person's tasks that run
in the next 24 hours, in their time (`Routines::upcoming()`), or says nothing is scheduled.
"Is my alarm set?" is then answered from what is so. An answer that says nothing is scheduled
without having listed the tasks is sent back once (`Routines::unchecked()`).

`schedule_task` also makes a report (`kind` `report`), shared with the organisation or the
installation (`owner`) when the person asks and the policy lets them, and told only when there is
something new (`notify` `relevant`).

**A duplicate is refused by the tool itself.** A task that already does the same thing (same
kind, same words or title, same time) comes back as an error that names its id and points to
`update_scheduled_task`. A description asking the model not to duplicate is one it can ignore.
`Routines::update($scope, $id, $changes)` is the same change in code, and `PUT …/routines/{id}`
in the chat API takes the same fields, `notify` among them. A change that would make a task a copy
of another of the person's active ones is refused the same way. The scheduled page's *Edit*
button saves through it (see the Screens guide).

**How runs happen.** `llm:routines` runs every minute. A task runs with its own space's
assistant: the analyst's (space `admin`) with the analyst, not with the chat assistant the tick
was built with.

1. It **claims** what is due. One statement moves the next run on and holds the task, only if
   the task is still due as it was read, so a second tick or a second host claims nothing and no
   task runs twice.
2. It runs what it claimed there and then. With `'llm' => ['chat' => ['task_queue' => true]]` it
   queues each one instead, and a worker runs it, so a report that reads for a minute holds up no
   other.

**What a run is sent, and how long it may read.** A run of an ask is sent its prompt alone: not
the conversation, its summary or the last run. Given those, a model copies the last run's layout
and way of working, and the same prompt on the same data gives a different table each time, with
right figures in wrong rows that no figures check can see. So the prompt carries everything the
runs need: which figures, which period, the table with its columns and rows. `schedule_task` asks
for a prompt that stands on its own. The answer is still written into the conversation, run after
run.

**A correction changes the prompt.** In a conversation that a task's runs are answered into, the
model is told each task's id, title and prompt, and that a run is given the prompt alone
(`Routines::inConversation()`). When the person corrects what the runs give ("add Cyprus", "without
PRO-10", "a table, not a list"), the model calls `update_scheduled_task` with the whole prompt again,
standing on its own and including the correction, and says in one sentence what changed. In that
conversation the tool is offered at once, not behind the tasks skill. A question about a run ("why
did it fall yesterday?") is answered in the conversation and changes nothing. When it is not clear
which one it is, the model asks. The prompt as it stands is what the page's *Edit* shows.

**An ask made before this rewrites its prompt once.** An ask that already had a conversation was
corrected there, and its prompt does not say so. The migration `add_needs_rewrite_to_ai_routines`
marks those (`needs_rewrite`). Before such a task's next run, the prompt is written again, standing
on its own, from the conversation by one call (`Conversations::standalone()`,
`Conversations::STANDALONE`), and the run uses it. The old and the new prompt go to
`changelog_events` (`ai_routine`, `prompt.standalone`). A provider that fails leaves the rewrite
owed, and the run goes on with the prompt it has. A task whose conversation is gone owes nothing.

A run, ask or report, may take at least `Conversations::SCHEDULED_ROUNDS`
(20) rounds, or `'llm' => ['chat' => ['scheduled_rounds' => …]]`, or the assistant's `rounds()`
where that is more. Nobody is waiting on it, and the turn budget (`turn_budget`), not the round
count, is what bounds its cost.

**A run reads before it writes.** A run's first round must call a tool (`tool_choice: required`,
through `Client::readingFirst()`), for an ask and for a report. Without it, a model can write
today's report from figures it already has and read nothing. A provider
that refuses `required` is asked again free to choose.

**A run shows no warning about its figures.** The figures check corrects a run as it corrects any
answer: the model writes again with the results in front of it and a tool call required where it
read nothing (see the Tools guide). If numbers are still not borne out after that, the run is kept
whole, without the line the check puts under an answer, and its owner is told as for any run.
Readers lose trust in a report that carries warnings, and a warning does not make a number
right. The numbers are kept for the developers instead, in the message's and the run's
`extra.untraced`.

**"Run now"** — the scheduled page's button, or `POST /chat/routines/{id}/run` — goes to the
worker, as a question in Ask does, whatever `task_queue` says (`Routines::runNow()`). The API
answers 202. The task is held as a claimed run is (`locked_until`), and says `running` until that
run has finished: the page shows "Running…" and offers no second run. The server-rendered page
reloads every 15 seconds while one is running, and the SPA reads the list again. A second press
meanwhile is refused ("It is already running."), and so is a run the policy would refuse, at once
rather than from the worker. Without a queue worker, `'llm' => ['chat' => ['answer_in_request' =>
true]]` runs it in the request. A queue that will not take it also gets the run in the request,
rather than none.

After each run:

- The run is recorded in `pramnos.ai_task_runs` and the owner is told.
- A question tells the owner with `Chat\RoutineReady`, or the class `chat.routine_notification`
  names, constructed with the title, whether it worked, why not, and the link. The link of a run
  that answered opens at that answer, not at the top of a conversation holding every run:
  `Routines::toMessage()` adds `m=<message>` and the fragment `#pf-chat-m<message>`.
- A report's reader whose subscription asks for email (`subscribe($userId, $id, email: true)`,
  "Receive it by email too" on the scheduled page, `email` on the chat API's subscribe, or asking
  for it in Ask) gets the report itself by email:
  `RoutineReady::toMail()`, with its title, its words drawn from Markdown, and the link to ask
  about it. The notification class is given the report's words and that choice as its fifth and
  sixth arguments, and an application's own class written for four may ignore them. A failed run
  sends no email.
- Every model call a scheduled run makes is marked with its task, in `llm_calls.routine_id`. The
  analyst's spend shows the tasks' runs apart from conversations. The purpose stays the space's,
  because it is what routes the call.
- A reminder tells the owner with `Chat\TaskReminder`, or `chat.reminder_notification`, given the
  words and the link.
- Both go to the bell, and as a push where the owner has a browser subscribed. `'llm' => ['chat'
  => ['notify_via' => ['database']]]` keeps them to the bell; the list names the channels allowed
  (`database`, `push`).
- **The companion's notifications, through its own app where the application says so.** The
  companion's assistant (the `chat` space and every persona's `chat:<persona>`) may live in its own
  app, a PWA whose devices subscribe through the conversation API. The application names it,
  `'llm' => ['chat' => ['app_url' => 'https://app.example/']]`, and pushes then open that app.
  Which channel the companion tells through is the application's choice:
  `'llm' => ['chat' => ['notify' => ['channel' => 'app']]]` keeps them to the app alone. Without
  it, they are the site's ordinary notifications, like any other. With `app`:
    - **Which notifications:** a task of those spaces, a calendar reminder, a share made there and
      the morning's thought.
    - **Where they go:** push to that app's devices alone (`pushApp()`, see the Push guide), and
      the push opens the app. They never go to the site's bell (`database`) or to the site's
      devices: the companion's person is not necessarily somebody who uses the site.
    - **No app URL:** they go nowhere, and what they were about waits in the app's own pages.
    - **The bell:** an application that wants it too says so with
      `'llm' => ['chat' => ['companion_notify_via' => ['database', 'push']]]`.
    - **Which classes:** `Chat\TellsItsApp` and `RoutineReady::channels($notifiable, $app, $space)` do
      this for `RoutineReady`, `TaskReminder` and `SharedWithYou`. An application's own class that
      extends one of them has it too, and one written from scratch uses the trait.
- A one-off is done once it ran.
- A notification's link that was built with no site address, as in a cron run with no `APP_URL`,
  starts from the site's root rather than from the page the notification is opened on.
- Deleting a task removes its readers and the record of its runs.
- Times read back from the database are read as UTC, which is how they are written. MySQL answers
  them without an offset, so `next_run_local` showed a time shifted by PHP's zone.
  `Routines::utc()` does the reading.
- Three failed runs in a row pause a task, and the owner is told why. Resuming it starts the
  count again.

The question a run asks carries the day on the owner's clock.

**Who may read a shared report.** A report carries what was read with its maker's rights, so in
the administrators' space it is never sent to — nor readable by — somebody below the analyst's floor
(`'llm' => ['analyst' => ['floor' => 98]]`, else the administration's default usertype), whatever
its audience names, and the form offers only roles at or above it. `TaskPolicy::readerFloor($task)`
is where an application gated otherwise answers; Ask AI's own reports have no floor.

`'llm' => ['analyst' => ['reports_below_floor' => true]]` lets an application send analyst reports
lower: the form then offers every role, and a reader below the floor — somebody who cannot open
Ask — reads each run **read only**: its link opens the report as it was written, with nothing to
ask and nothing copied into an Ask they cannot use. A conversation or artifact shared with such a
person reads the same way (`Shares::snapshot()`), instead of becoming a conversation of their own.

**A report's email** carries the day it ran in its subject (`Weekly figures — 2026-10-28`), on
the task's clock, so a mailbox of daily reports with one title tells them apart:
`'llm' => ['chat' => ['report_date_format' => 'd/m/Y']]` sets the format, `''` leaves it out.
The day reaches the notification class as its seventh argument; a class of the application's own
written for six ignores it. A report can be emailed from the start: *Email the report to me too*
on the form (ticked), or `email: true` to `schedule_task`.

A chart in a report reaches the email as a small table of its labels and numbers
(`Markdown::forEmail()`): a mail client runs no script to draw it.

Each report's email has its own unsubscribe list, `askreport-{id}`: the link in it stops that
report's email and no other, and is the same switch as *Stop the email* on the page — turning the
email back on from the page, the form or Ask works at once.

**One's own report by email.** The Scheduled page offers *Email it to me* / *Stop the email* on each
of the person's own reports, as it offers *Receive it by email too* on a shared one (`mine()`
carries `email` per task). Where an application shows no notifications — no bell — a run's
database notification is never seen, and email is the only way its owner hears of it.

The schedule form shows only what applies (`data-pf-show-when`; everything without JavaScript):
the time fields for the cadence chosen, *For*, *Tell readers* and the email box for a report, the
readers for a report shared with an organisation or everyone.

**What the tasks cost** is read from `pramnos.ai_task_runs.cost`, the price of each run's model calls
recorded once however many people receive the report (`Chat\TaskCosts`). It shows in two
places with nothing to configure:

- on `/admin/Ai`, a card listing each task's runs and cost over the last 30 days and their
  share of everything the call log priced, once any scheduled task has run;
- on the open task's card of the Scheduled page, its runs, total and each run's cost. A
  controller's `scheduledExtras()` that returns `task` markup replaces it.

`TaskCosts::byTask($since)` gives the same figures to an application's own screen. A run whose
calls were not priced is counted apart, not as zero; a reminder asks no model and costs nothing.

**`Chat\TaskPolicy`**, or the class `chat.task_policy` names, holds the rules around tasks. Every
method has a default, so an application overrides only what it has:

| Method | Default |
|---|---|
| `refusal($scope, $kind, $adding)` | The assistant's `routineRefusal()`. A reminder is asked as a run, never as adding, so it does not count against a limit on active tasks. An application that offers reminders without scheduled questions returns null for them |
| `scope($task)` | The maker, in the organisation and space it was made in |
| `timezone($task)` | The zone it was made in; a task about a site returns that site's |
| `stillAllowed($task)` | `true`. An application with organisations checks the maker is still a member: false pauses the task and tells its maker |
| `canManage($scope, $owner)` | `user` always; `organization` inside an organisation at usertype 80 or more; `global` at 90 or more |
| `canSee($userId, $task)` | Whether a person may read a shared report and subscribe: its maker; for an organisation's, a `member()` of it; then the readers its maker chose (`audience`), or — when none were chosen — a usertype no lower than the maker's, because a report runs with the maker's rights |
| `audienceUsers($names)`, `audienceNames($ids)` | The named readers: found by username or email (`name => userid`), and shown back by username |
| `member($userId, $orgId)` | `true`. An application with organisations answers here |
| `audience($task)` | The maker, and each subscriber `canSee()` still allows, checked at every run |
| `resourceLabel($task)` | `''`. What a task is about as people read it ("GeekDom", not "property 42"), for the notification's title and the report's question |
| `resourceExists($task)` | `true`. False pauses a report and tells its maker, without counting a failure |
| `link($task, $run)` | A report's run: `chat/report/{run}`. Otherwise the conversation |
| `onRan($task, $run)` | Nothing. For a message in another chat, or for charging; what it throws is logged |
| `maxFailures()` | 3 |

### Shared reports

A report is a task of `kind` `report`. Its `owner` says who may read it:

| `owner` | Readers | Who may make one (default) |
|---|---|---|
| `user` | Its maker | Anybody |
| `organization` | Members of its organisation, by subscription | usertype 80 or more, inside an organisation |
| `global` | The whole installation, by subscription | usertype 90 or more |

```php
$tasks->create($scope, ['kind' => 'report', 'owner' => 'organization', 'notify' => 'relevant',
    'title' => 'Weekly bookings', 'prompt' => 'Bookings this week against last week, by property',
    'cadence' => 'weekly', 'day' => 1, 'at' => '08:00', 'resource_type' => 'property', 'resource_id' => 42]);
$tasks->subscribe($userId, $reportId);           // null, or why not
$tasks->reports($scope);                          // the shared reports here, with `subscribed` and `latest_run`
```

**How a report runs.** `Conversations::report()` asks once, as its maker, and keeps nothing as a
conversation:

- The assistant's write tools (`Assistant::writes()`), the memory and the scheduling tools are
  left out. What the maker told the assistant about themselves is not in the prompt either, since
  others read the result.
- The run is kept in `pramnos.ai_task_runs`: content, cost, the model's steps, and who was told.
- The run is charged once, however many people read it.
- A failure tells the maker only. Readers get reports, not errors.

**Told only when it matters.** With `notify` `relevant`, the model decides through a
`report_relevance` tool. It is forced on the round before the last, because a decision asked for
only in words is one a model forgets. A run that decides there is nothing new tells nobody and is
still kept. A run with no decision tells everyone, so a report is never silent by omission.

**Who reads it.** Readers are re-checked at every run through `audience()`, so a member who lost
the right stops receiving it. The default `canSee()` is strict: a reader of lower standing than
the maker would see what the maker's rights read. An application with roles says here who may
read, such as the readers of the property the report is about.

**The maker chooses.** A shared report can name its readers, kept in `pramnos.ai_routines.audience`:
everyone from a role up, people by name, or both. They are still only inside the organisation for
an organisation's report. The choice opens the report to people below the maker's standing, on
purpose: they read what the maker's rights read.

```php
$tasks->create($scope, ['kind' => 'report', 'owner' => 'global', … ,
    'audience_role'  => 'admin',                 // a role, as app.php's `roles` sets it
    'audience_users' => 'maria, nikos@example.com', // usernames or emails
]);
$tasks->create($scope, [… , 'audience' => ['min_usertype' => 90, 'users' => [7, 12]]]);
$tasks->update($scope, $id, ['audience_role' => '', 'audience_users' => '']);   // back to the default
```

The scheduled page offers both fields beside "For" when a report is shared, and the open report's
card lets its maker change them (`scheduledupdate` with `audience`). One person's task has no
readers to choose.

**Asking about a report.** A report's notification links to `chat/report/{run}`
(`ChatPageController::report()`, or `POST …/runs/{id}/continue`). That opens the run as a
conversation of the reader's own, holding the report, through `Routines::continueRun($viewer,
$runId)`. What they ask next runs with their own rights, not the maker's. Opening the same run
again continues the same conversation while it exists (kept per reader in the run's
`extra.opened`).

**Personal data.** `Routines::forUser($userId)` answers what is kept about a person: the tasks
they made, everywhere, and the reports they read.

**When a member leaves.** `ownedBy($orgId, $userId)` lists what a person has in an organisation:
their tasks, and the shared tasks they read. `transfer($orgId, $from, $to, $only = null)` hands
those tasks to another member:

- Each task keeps its schedule and history, but not its conversation.
- Each is checked again as the new owner's, and one they may not run stays paused, saying why.
- The leaver's subscriptions are removed.
- The new owner is told.

```php
// before removing a member, once somebody chose who takes over
$tasks->transfer($orgId, $leaving, $successor);
```

**Asking who takes over.** `handoverChoices($userId)` answers what a leaving person is asked,
organisation by organisation: their `shared` tasks (reports their organisation or the installation
receives), their `personal` ones, and the `successors` who may take them,
`TaskPolicy::successors($orgId, $leaving)`. By default that is the organisation's other active
members, and nobody outside an organisation. `handover($userId, [$orgId => ['to' => $id,
'personal' => true]])` performs the choice: shared tasks go to the successor, the person's own
only with `personal`, and a successor the policy does not offer moves nothing.

The account's delete page asks this and hands over before the erase (see the Authentication
Guide). An application whose member removal is its own flow does the same with two calls:

```php
// app/Controllers/OrganizationMembers.php — removing a member who was asked who takes over
$tasks   = new \Pramnos\Llm\Chat\Routines(new \Pramnos\Llm\Chat\Conversations(\Pramnos\Llm\Chat\Chat::assistant()));
$offered = $tasks->handoverChoices($leaving);        // draw a choice of successor per organisation
$tasks->handover($leaving, [$orgId => ['to' => (int) $_POST['successor'], 'personal' => !empty($_POST['personal'])]]);
// then remove the membership; what was not handed over stays the leaver's, paused by
// TaskPolicy::stillAllowed() at its next run if the application checks membership there
```

### Sending a task as a metrics report

Where the application has metrics, a daily, weekly or monthly task can become a report with tables
and charts: `$tasks->asReport($scope, $id)`, or `POST /chat/routines/{id}/report`. The report gets
the cards the task's words describe and an analysis card that reads its numbers as the task asks.
It is mailed on the same cadence to the owner and to the task's readers by mail. The task is
paused, and the report belongs to its owner to change. See the Metrics guide, *Reports*.
