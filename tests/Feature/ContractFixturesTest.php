<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\Comments\Models\Comment;
use RoundlyConsulting\PackageToolkit\Enums\KeyType;
use RoundlyConsulting\Tickets\Enums\ActivityType;
use RoundlyConsulting\Tickets\Enums\ActivityVisibility;
use RoundlyConsulting\Tickets\Enums\AuthorRole;
use RoundlyConsulting\Tickets\Enums\Automation;
use RoundlyConsulting\Tickets\Enums\FieldType;
use RoundlyConsulting\Tickets\Enums\LinkType;
use RoundlyConsulting\Tickets\Enums\NotificationType;
use RoundlyConsulting\Tickets\Enums\StatusCategory;
use RoundlyConsulting\Tickets\Enums\TicketChannel;
use RoundlyConsulting\Tickets\Enums\TicketPriority;
use RoundlyConsulting\Tickets\Enums\TicketStatus;
use RoundlyConsulting\Tickets\Facades\Tickets;
use RoundlyConsulting\Tickets\Http\Queries\TicketEagerLoads;
use RoundlyConsulting\Tickets\Http\Queries\TicketIndexQuery;
use RoundlyConsulting\Tickets\Http\Resources\TicketActivityResource;
use RoundlyConsulting\Tickets\Http\Resources\TicketCategoryResource;
use RoundlyConsulting\Tickets\Http\Resources\TicketCommentResource;
use RoundlyConsulting\Tickets\Http\Resources\TicketFieldResource;
use RoundlyConsulting\Tickets\Http\Resources\TicketResource;
use RoundlyConsulting\Tickets\Http\Viewer;
use RoundlyConsulting\Tickets\Models\Ticket;
use RoundlyConsulting\Tickets\Models\TicketActivity;
use RoundlyConsulting\Tickets\Models\TicketField;
use RoundlyConsulting\Tickets\Models\TicketGuest;
use RoundlyConsulting\Tickets\Support\Durations;
use RoundlyConsulting\Tickets\Support\EnumLabels;
use RoundlyConsulting\Tickets\Support\MailText;
use RoundlyConsulting\Tickets\Tests\Fixtures\Models\Project;
use RoundlyConsulting\Tickets\Tests\Fixtures\Models\Team;
use RoundlyConsulting\Tickets\Tests\Fixtures\Models\User;

/*
 * The contract fixtures the Rust twin (tickets-for-rust-laravel) copies byte-identical: the tickets
 * tables' SQLite schema; the enum labels, colors and text rules in en + sk; and a fixed scenario's
 * references, lifecycle, activities, events, notifications, resources and index queries. Ids are
 * relative to each table's first row of the scenario (1-based); host types are class basenames,
 * the ticket's `ticket`, the guest's `ticket_guest`, a comment's `comment` — the morph names the
 * Rust twin's models carry. Run with TICKETS_WRITE_CONTRACT=1 to rewrite them. Only bigint keys on
 * SQLite produce them.
 */

function ticketsContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('TICKETS_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** @param array<mixed> $value */
function ticketsContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
}

/** The message of the exception `$call` throws. */
function ticketsContractError(Closure $call): string
{
    try {
        $call();
    } catch (Throwable $e) {
        return $e->getMessage();
    }

    throw new LogicException('Expected the call to throw.');
}

/**
 * Relative ids: the scenario's first row of each table is 1.
 */
final class TicketsContractIds
{
    /** @var array<string, int> */
    public static array $base = [];

    public static function reset(): void
    {
        self::$base = [];
    }

    public static function morph(string $type): string
    {
        return match ($type) {
            Ticket::class => 'ticket',
            TicketGuest::class => 'ticket_guest',
            Comment::class => 'comment',
            default => class_basename($type),
        };
    }

    public static function id(string $table, int|string|null $id): ?int
    {
        if ($id === null) {
            return null;
        }

        return (int) $id - (self::$base[$table] ?? 0) + 1;
    }

    public static function mark(string $table, int|string $first): void
    {
        self::$base[$table] ??= (int) $first;
    }

    public static function tableOf(string $type): string
    {
        return match (self::morph($type)) {
            'ticket' => 'tickets',
            'ticket_guest' => 'ticket_guests',
            'comment' => 'comments',
            'User' => 'users',
            'Team' => 'teams',
            'Project' => 'projects',
            default => $type,
        };
    }

    public static function ref(?Model $model): ?array
    {
        if ($model === null) {
            return null;
        }

        return ['type' => self::morph($model->getMorphClass()), 'id' => self::id($model->getTable(), $model->getKey())];
    }

    /**
     * Normalises stored values: `{type, id}` pairs, class names and keys under a known type.
     */
    public static function normalize(mixed $value): mixed
    {
        if (is_array($value)) {
            if (isset($value['type'], $value['id']) && is_string($value['type']) && (class_exists($value['type']) || in_array($value['type'], ['User', 'Team', 'Project'], true))) {
                $value['id'] = self::id(self::tableOf($value['type']), $value['id']);
                $value['type'] = self::morph($value['type']);
            }

            return array_map(self::normalize(...), $value);
        }

        if (is_string($value) && class_exists($value) && is_subclass_of($value, Model::class)) {
            return self::morph($value);
        }

        return $value;
    }
}

/** Every public property of an event, models as references, enums as values. */
function ticketsContractEvent(object $event): array
{
    $out = ['event' => class_basename($event)];

    foreach (get_object_vars($event) as $name => $value) {
        $out[$name] = ticketsContractValue($value);
    }

    return $out;
}

function ticketsContractValue(mixed $value): mixed
{
    return match (true) {
        $value instanceof Ticket => $value->reference,
        $value instanceof Model => TicketsContractIds::ref($value),
        $value instanceof BackedEnum => $value->value,
        $value instanceof DateTimeInterface => CarbonImmutable::instance($value)->toIso8601String(),
        is_array($value) => array_map(ticketsContractValue(...), $value),
        is_object($value) => array_map(ticketsContractValue(...), get_object_vars($value)),
        default => $value,
    };
}

/** A resource as JSON, for `$user`. */
function ticketsContractResource(Closure $resource, Model $user): array
{
    $request = Request::create('/');
    $request->setUserResolver(static fn (): Model => $user);
    Viewer::user($user)->attach($request);

    return TicketsContractIds::normalize(json_decode((string) json_encode($resource($request)), true));
}

/** The references an index query returns for `$user`. */
function ticketsContractIndex(string $query, Model $user): array|string
{
    $request = Request::create('/api/tickets?'.$query);
    $request->setUserResolver(static fn (): Model => $user);

    try {
        // Ties break by key, as the API's index does: SQL leaves them unordered otherwise.
        return TicketIndexQuery::for($request, Viewer::user($user))->orderBy('id')->get()->pluck('reference')->all();
    } catch (Throwable $e) {
        return class_basename($e).': '.$e->getMessage();
    }
}

beforeEach(function (): void {
    if (Schema::getConnection()->getDriverName() !== 'sqlite'
        || KeyType::fromConfig('tickets.primary_key_type') !== KeyType::BigInt
        || KeyType::fromConfig('tickets.key_type') !== KeyType::BigInt) {
        $this->markTestSkipped('The contract fixtures come from SQLite with bigint keys.');
    }

    TicketsContractIds::reset();
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    App::setLocale('en');
});

it('matches the schema contract fixture', function (): void {
    $tables = [];

    foreach (['ticket_categories', 'ticket_sequences', 'ticket_guests', 'tickets', 'ticket_fields', 'ticket_tags', 'ticket_tag', 'ticket_watchers', 'ticket_links', 'ticket_activities'] as $table) {
        $indexes = array_map(static fn (array $index): array => [
            'name' => $index['name'],
            'columns' => $index['columns'],
            'unique' => (bool) $index['unique'],
            'primary' => (bool) $index['primary'],
        ], Schema::getIndexes($table));
        usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $foreignKeys = array_map(static fn (array $key): array => [
            'columns' => $key['columns'],
            'foreign_table' => $key['foreign_table'],
            'foreign_columns' => $key['foreign_columns'],
            'on_update' => strtolower((string) $key['on_update']),
            'on_delete' => strtolower((string) $key['on_delete']),
        ], Schema::getForeignKeys($table));
        usort($foreignKeys, static fn (array $a, array $b): int => strcmp(implode(',', $a['columns']), implode(',', $b['columns'])));

        $tables[$table] = [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => (bool) $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => (bool) $column['auto_increment'],
            ], Schema::getColumns($table)),
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ];
    }

    ticketsContract('schema.sqlite.json', ticketsContractJson($tables));
});

it('matches the text contract fixture', function (): void {
    $enums = [
        'activity_type' => ActivityType::cases(),
        'activity_visibility' => ActivityVisibility::cases(),
        'author_role' => AuthorRole::cases(),
        'automation' => Automation::cases(),
        'field_type' => FieldType::cases(),
        'link_type' => LinkType::cases(),
        'notification_type' => NotificationType::cases(),
        'status_category' => StatusCategory::cases(),
        'ticket_channel' => TicketChannel::cases(),
        'ticket_priority' => TicketPriority::cases(),
        'ticket_status' => TicketStatus::cases(),
    ];

    $labels = [];

    foreach (['en', 'sk'] as $locale) {
        App::setLocale($locale);

        foreach ($enums as $name => $cases) {
            foreach ($cases as $case) {
                $entry = ['label' => EnumLabels::of($case)];

                if (method_exists($case, 'color')) {
                    $entry['color'] = $case->color();
                }

                if ($case instanceof LinkType) {
                    $entry['inverse'] = $case->inverse();
                    $entry['inverse_label'] = $case->inverseLabel();
                    $entry['symmetric'] = $case->isSymmetric();
                    $entry['acyclic'] = $case->isAcyclic();
                }

                if ($case instanceof ActivityType) {
                    $entry['visibility'] = $case->defaultVisibility()->value;
                }

                if ($case instanceof TicketStatus) {
                    $entry['category'] = $case->category()->value;
                }

                if ($case instanceof TicketPriority) {
                    $entry['weight'] = $case->weight();
                }

                if ($case instanceof NotificationType) {
                    $entry['reaches_requesters'] = $case->reachesRequesters();
                }

                if ($case instanceof FieldType) {
                    $entry['attribute_type'] = $case->attributeType()->value;
                    $entry['has_options'] = $case->hasOptions();
                }

                $labels[$locale][$name][$case->value] = $entry;
            }
        }
    }

    App::setLocale('en');

    $automations = [];

    foreach (Automation::cases() as $automation) {
        $automations[$automation->value] = [
            'sources' => array_map(static fn (StatusCategory $category): string => $category->value, $automation->sources()),
            'targets' => array_map(static fn (StatusCategory $category): string => $category->value, $automation->targets()),
        ];
    }

    $durations = [];

    foreach (['P7D', 'PT4H', 'P1M', 'P1Y2M3DT4H5M6S', 'P2W', 'P0D', 'PT0S', 'P', 'PT', '7 days', 'p7d', 'P1DT', 'PT1.5H', '-P1D'] as $text) {
        $interval = Durations::parse($text);
        $durations[$text] = $interval === null ? null : (int) $interval->totalSeconds;
    }

    $escapes = [];

    foreach (['plain', '*bold* _x_', '[link](http://a)', '# heading', 'a\\b', '`code` ~s~ |t| {x} !'] as $text) {
        $escapes[$text] = MailText::escape($text);
    }

    $excerpts = [
        'short' => MailText::excerpt('Short reply.'),
        'long' => MailText::excerpt(str_repeat('word ', 300)),
        'markdown' => MailText::excerpt('**Fix** [here](x)'),
    ];

    ticketsContract('text.json', ticketsContractJson([
        'enums' => $labels,
        'automations' => $automations,
        'durations' => $durations,
        'mail_escape' => $escapes,
        'mail_excerpt' => $excerpts,
    ]));
});

it('matches the wire contract fixture', function (): void {
    defineAgents();
    config()->set('tickets.notifications.url', 'https://desk.example.test/tickets/{reference}');
    $start = CarbonImmutable::parse('2026-01-05 09:00:00');
    CarbonImmutable::setTestNow($start);
    Carbon::setTestNow($start);

    $events = [];
    $eventClasses = array_map(
        static fn (string $file): string => 'RoundlyConsulting\\Tickets\\Events\\'.basename($file, '.php'),
        glob(__DIR__.'/../../src/Events/*.php') ?: [],
    );
    sort($eventClasses);

    foreach ($eventClasses as $class) {
        Event::listen($class, static function (object $event) use (&$events): void {
            $events[] = ticketsContractEvent($event);
        });
    }

    Notification::fake();

    $ada = User::query()->create(['name' => 'Ada', 'email' => 'ada@example.test']);
    TicketsContractIds::mark('users', $ada->getKey());
    $grace = User::query()->create(['name' => 'Grace', 'email' => 'grace@example.test', 'is_agent' => true]);
    $cy = User::query()->create(['name' => 'Cy', 'email' => 'cy@example.test']);
    $linus = User::query()->create(['name' => 'Linus', 'email' => 'linus@example.test', 'is_agent' => true]);
    $ops = Team::query()->create(['name' => 'Ops']);
    TicketsContractIds::mark('teams', $ops->getKey());
    $acme = Project::query()->create(['name' => 'Acme', 'key' => 'SUP']);
    TicketsContractIds::mark('projects', $acme->getKey());

    // Categories: Hardware (defaults) > Printers.
    $hardware = Tickets::categories()->make(['en' => 'Hardware', 'sk' => 'Hardvér'])
        ->defaults(priority: 'high', assignee: $grace, dueIn: 'P1D')
        ->create();
    TicketsContractIds::mark('ticket_categories', $hardware->getKey());
    $printers = Tickets::categories()->make('Printers')->under($hardware)->create();

    // Fields: a required serial under Hardware, a choice, a requester-editable flag, a global number.
    $serial = Tickets::fields()->make('serial', FieldType::Text)->label(['en' => 'Serial number', 'sk' => 'Sériové číslo'])
        ->required()->rules(['min:3'])->category($hardware)->define();
    TicketsContractIds::mark('ticket_fields', $serial->getKey());
    Tickets::fields()->make('model', FieldType::Select)->options(['laserjet' => 'LaserJet', 'inkjet' => 'Inkjet'])->category($hardware)->define();
    Tickets::fields()->make('urgent', FieldType::Boolean)->requesterEditable()->define();
    Tickets::fields()->make('order_no', FieldType::Number)->agentOnly()->define();

    $errors = [];
    $errors['missing_required'] = ticketsContractError(fn () => Tickets::make()->subject('No serial')->requester($ada)->category($printers)->asSystem()->create());
    $errors['not_editable'] = ticketsContractError(fn () => Tickets::make()->subject('Requester serial')->requester($ada)->category($printers)->fields(['serial' => 'SN-1'])->by($ada)->create());
    $errors['field_rule'] = ticketsContractError(fn () => Tickets::make()->subject('Short serial')->requester($ada)->category($printers)->fields(['serial' => 'ab'])->by($grace)->create());
    $errors['unknown_field'] = ticketsContractError(fn () => Tickets::make()->subject('Unknown')->requester($ada)->fields(['nope' => 1])->by($ada)->create());
    $errors['select_option'] = ticketsContractError(fn () => Tickets::make()->subject('Bad model')->requester($ada)->category($printers)->fields(['serial' => 'SN-1', 'model' => 'dot'])->asSystem()->create());
    $errors['subject'] = ticketsContractError(fn () => Tickets::make()->subject('')->requester($ada)->by($ada)->create());

    // A: global, printers, category defaults (priority, assignee, due), tags, fields.
    $a = Tickets::make()->subject('Printer on floor 3 is jammed')->description('Paper jam E-102.')
        ->requester($ada)->category($printers)->fields(['serial' => 'SN-12345', 'model' => 'laserjet', 'urgent' => true])
        ->tags(['printer', 'Floor 3'])->channel('email')->by($grace)->create();
    TicketsContractIds::mark('tickets', $a->getKey());

    CarbonImmutable::setTestNow($start->addMinutes(5));
    Carbon::setTestNow($start->addMinutes(5));
    // B: a guest requester.
    $b = Tickets::make()->subject('Cannot log in')->guest(['name' => 'Gus', 'email' => 'Gus@Example.test'])->channel('web')->asSystem()->create();
    TicketsContractIds::mark('ticket_guests', (int) $b->requester_id);

    // C, D: project tickets, SUP-1 and SUP-2.
    $c = Tickets::project($acme)->make()->subject('Invoice wrong')->requester($cy)->priority('urgent')->by($cy)->create();
    $d = Tickets::project($acme)->make()->subject('Invoice wrong again')->requester($cy)->by($cy)->create();

    $references = [];

    foreach ([$a, $b, $c, $d] as $ticket) {
        $ticket->refresh();
        $references[] = [
            'reference' => $ticket->reference,
            'number' => $ticket->number,
            'sequence_scope' => str_replace(Project::class, 'Project', $ticket->sequence_scope),
            'status' => $ticket->status?->value,
            'priority' => $ticket->priority,
            'channel' => $ticket->channel,
            'category' => TicketsContractIds::id('ticket_categories', $ticket->category_id),
            'requester' => TicketsContractIds::ref($ticket->requester),
            'assignee' => TicketsContractIds::ref($ticket->assignee),
            'project' => TicketsContractIds::ref($ticket->project),
            'due_at' => $ticket->due_at?->toIso8601String(),
            'assigned_at' => $ticket->assigned_at?->toIso8601String(),
            'last_activity_at' => $ticket->last_activity_at?->toIso8601String(),
        ];
    }

    // The lifecycle on A: work, wait, the requester's reply, hold, resume, resolve, reopen, close.
    $at = static function (int $minutes) use ($start): void {
        CarbonImmutable::setTestNow($start->addMinutes($minutes));
        Carbon::setTestNow($start->addMinutes($minutes));
    };
    $at(10);
    Tickets::for($a)->by($grace)->start();
    $at(11);
    Tickets::for($a)->by($grace)->reply('A technician is on the way.', transition: 'wait');
    $at(12);
    Tickets::for($a)->by($grace)->note('Roller worn out, @Cy knows.');
    $at(13);
    Tickets::for($a)->by($ada)->reply('Still jammed.');
    $at(14);
    Tickets::for($a)->by($grace)->hold('Waiting for the spare part.');
    $at(15);
    Tickets::for($a)->by($grace)->resume();
    $at(16);
    Tickets::for($a)->by($grace)->resolve('Roller replaced.');
    $at(17);
    Tickets::for($a)->by($ada)->reopen('It jams again.');
    $at(18);
    Tickets::for($a)->by($grace)->resolve();
    $at(19);
    Tickets::for($a)->by($ada)->close();

    $errors['reply_closed'] = ticketsContractError(fn () => Tickets::for($a)->by($ada)->reply('Hello?'));
    $errors['unknown_transition'] = ticketsContractError(fn () => Tickets::for($b)->asSystem()->transition('teleport'));
    $errors['hold_without_reason'] = ticketsContractError(fn () => Tickets::for($b)->by($grace)->hold(''));

    // Assignment, watchers, tags and links on the others.
    $at(20);
    Tickets::for($b)->by($grace)->assign($ops);
    $at(21);
    Tickets::for($b)->by($linus)->claim();
    Tickets::for($b)->by($grace)->watchers()->add($cy);
    Tickets::for($b)->by($grace)->tags()->sync(['login', 'urgent']);
    Tickets::for($c)->by($grace)->links()->add($b, LinkType::Blocks);
    Tickets::for($d)->by($grace)->links()->add($c, LinkType::RelatesTo);
    $errors['link_cycle'] = ticketsContractError(fn () => Tickets::for($b)->by($grace)->links()->add($c, LinkType::Blocks));
    $errors['link_self'] = ticketsContractError(fn () => Tickets::for($b)->by($grace)->links()->add($b, LinkType::RelatesTo));
    $at(22);
    Tickets::for($b)->by($grace)->prioritize('low');
    Tickets::for($b)->by($grace)->due($start->addDay()->addHours(2));
    Tickets::for($b)->by($grace)->unassign();

    // Merge D into C.
    $at(25);
    Tickets::for($d)->by($cy)->reply('Same as SUP-1.');
    $merge = Tickets::for($d)->by($grace)->mergeInto($c, reason: 'Duplicate');
    $errors['merge_merged'] = ticketsContractError(fn () => Tickets::for($d)->by($grace)->mergeInto($c));

    // Due sweeps: C is due within the window, then overdue.
    Tickets::for($c)->by($grace)->due($start->addHours(3));
    $at(60);
    $soon = Tickets::sweep();
    $at(200);
    $late = Tickets::sweep();

    $tickets = [];

    foreach ([$a, $b, $c, $d] as $ticket) {
        $ticket->refresh();
        $tickets[$ticket->reference] = [
            'status' => $ticket->status?->value,
            'priority' => $ticket->priority,
            'assignee' => TicketsContractIds::ref($ticket->assignee),
            'due_at' => $ticket->due_at?->toIso8601String(),
            'first_responded_at' => $ticket->first_responded_at?->toIso8601String(),
            'resolved_at' => $ticket->resolved_at?->toIso8601String(),
            'closed_at' => $ticket->closed_at?->toIso8601String(),
            'last_activity_at' => $ticket->last_activity_at?->toIso8601String(),
            'merged_into' => $ticket->mergedInto?->reference,
            'guest_access_version' => $ticket->guest_access_version,
            'due_soon_notified_at' => $ticket->due_soon_notified_at?->toIso8601String(),
            'overdue_notified_at' => $ticket->overdue_notified_at?->toIso8601String(),
            'tags' => $ticket->tags()->orderBy('name')->pluck('slug')->all(),
            'watchers' => $ticket->watchers()->orderBy('id')->get()->map(static fn ($watch): array => [
                'watcher' => TicketsContractIds::normalize(['type' => $watch->watcher_type, 'id' => $watch->watcher_id]),
                'auto' => $watch->auto,
            ])->all(),
            'fields' => Tickets::for($ticket)->fields()->all(),
            'thread' => Tickets::for($ticket)->thread(internal: true)->map(static fn (Comment $comment): array => [
                'body' => $comment->comment,
                'author' => $comment->actor_type === null ? null : TicketsContractIds::normalize(['type' => $comment->actor_type, 'id' => $comment->actor_id]),
                'status' => $comment->status->value,
                'meta' => $comment->meta,
            ])->all(),
            'activity' => TicketActivity::query()->where('ticket_id', $ticket->getKey())->orderBy('occurred_at')->orderBy('id')->get()
                ->map(static fn (TicketActivity $activity): array => [
                    'type' => $activity->type->value,
                    'visibility' => $activity->visibility->value,
                    'system' => $activity->is_system,
                    'actor' => $activity->actor_type === null ? null : TicketsContractIds::normalize(['type' => $activity->actor_type, 'id' => $activity->actor_id]),
                    'properties' => TicketsContractIds::normalize($activity->properties),
                    'occurred_at' => $activity->occurred_at->toIso8601String(),
                ])->all(),
        ];
    }

    $notifications = [];

    foreach (Notification::sentNotifications() as $notifiableClass => $byId) {
        foreach ($byId as $id => $byClass) {
            foreach ($byClass as $class => $sent) {
                foreach ($sent as $entry) {
                    $notification = $entry['notification'];
                    $notifiable = $notifiableClass::query()->find($id);
                    $mail = $notification->toMail($notifiable);
                    $notifications[] = [
                        'to' => TicketsContractIds::ref($notifiable),
                        'channels' => $entry['channels'],
                        'data' => TicketsContractIds::normalize($notification->toArray($notifiable)),
                        'mail' => [
                            'subject' => $mail->subject,
                            'greeting' => $mail->greeting,
                            'lines' => $mail->introLines,
                            'action' => $mail->actionText === null ? null : ['text' => $mail->actionText, 'url' => $mail->actionUrl],
                        ],
                    ];
                }
            }
        }
    }

    usort($notifications, static fn (array $x, array $y): int => [$x['data']['ticket'], $x['data']['type'], $x['to']['type'], $x['to']['id']]
        <=> [$y['data']['ticket'], $y['data']['type'], $y['to']['type'], $y['to']['id']]);

    // Resources: A for its agent and its requester, a note and an activity, the category tree.
    $at(201);
    $aFresh = Ticket::query()->findOrFail($a->getKey());
    $agentView = ticketsContractResource(static fn (Request $request): array => (new TicketResource(TicketEagerLoads::load($aFresh->fresh(), Viewer::user($grace))))->detailed()->toArray($request), $grace);
    $requesterView = ticketsContractResource(static fn (Request $request): array => (new TicketResource(TicketEagerLoads::load($aFresh->fresh(), Viewer::user($ada))))->detailed()->toArray($request), $ada);
    $guestTicket = ticketsContractResource(static fn (Request $request): array => (new TicketResource(TicketEagerLoads::load($b->fresh(), Viewer::user($grace))))->toArray($request), $grace);
    $comments = ticketsContractResource(static fn (Request $request): array => Tickets::for($a)->thread(internal: true)
        ->map(static fn (Comment $comment): array => (new TicketCommentResource($comment))->toArray($request))->all(), $grace);
    $publicActivity = ticketsContractResource(static fn (Request $request): array => Tickets::for($b)->activity()
        ->map(static fn (TicketActivity $activity): array => (new TicketActivityResource($activity))->toArray($request))->all(), $cy);
    $categories = ticketsContractResource(static fn (Request $request): array => Tickets::categories()->tree()
        ->map(static fn ($category): array => (new TicketCategoryResource($category))->toArray($request))->all(), $grace);
    $fields = ticketsContractResource(static fn (Request $request): array => array_map(
        static fn ($field): array => (new TicketFieldResource($field))->toArray($request),
        TicketField::query()->orderBy('position')->orderBy('id')->get()->all(),
    ), $ada);

    // Index queries, as agent and as requester.
    $index = [];

    foreach ([
        'agent:default' => ['', $grace],
        'agent:status' => ['filter[status]=closed,pending', $grace],
        'agent:category' => ['filter[category]='.$hardware->getKey().'&filter[category_descendants]=1', $grace],
        'agent:assignee_none' => ['filter[assignee]=none', $grace],
        'agent:assignee_me' => ['filter[assignee]=me', $grace],
        'agent:priority_sort' => ['sort=-priority,number', $grace],
        'agent:project' => ['filter[project]=project:'.$acme->getKey(), $grace],
        'agent:project_none' => ['filter[project]=none', $grace],
        'agent:tag' => ['filter[tag]=login', $grace],
        'agent:search' => ['filter[search]=invoice', $grace],
        'agent:search_reference' => ['filter[search]=sup-2', $grace],
        'agent:merged' => ['filter[merged]=true', $grace],
        'agent:overdue' => ['filter[overdue]=true', $grace],
        'agent:due_to' => ['filter[due_to]=2026-01-05', $grace],
        'agent:field' => ['filter[fields.serial]=SN-12345', $grace],
        'agent:field_flag' => ['filter[fields.urgent]=1', $grace],
        'agent:status_category' => ['filter[status_category]=open,active,waiting', $grace],
        'agent:channel' => ['filter[channel]=web', $grace],
        'agent:bad_date' => ['filter[created_from]=yesterdayish', $grace],
        'requester:default' => ['', $ada],
        'requester:cy' => ['sort=number', $cy],
        'requester:watching' => ['filter[watching]=me', $cy],
        'requester:tag' => ['filter[tag]=login', $cy],
    ] as $name => [$query, $user]) {
        $index[$name] = ticketsContractIndex($query, $user);
    }

    ticketsContract('wire.json', ticketsContractJson([
        'references' => $references,
        'errors' => $errors,
        'merge' => ticketsContractValue($merge),
        'sweeps' => [ticketsContractValue($soon), ticketsContractValue($late)],
        'tickets' => $tickets,
        'events' => TicketsContractIds::normalize($events),
        'notifications' => $notifications,
        'resources' => [
            'agent' => $agentView,
            'requester' => $requesterView,
            'guest_ticket' => $guestTicket,
            'comments' => $comments,
            'public_activity' => $publicActivity,
            'categories' => $categories,
            'fields' => $fields,
        ],
        'index' => $index,
    ]));
});
