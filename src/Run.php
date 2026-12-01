<?php

declare(strict_types=1);

namespace Harness;

use function fiber\await;
use function fiber\await_all;
use function fiber\current;
use function fiber\go;
use function fiber\run;
use Harness\Event\InputRequested;
use Harness\Event\Interjected;
use Harness\Event\MessageEnded;
use Harness\Event\MessageResumed;
use Harness\Event\MessageStarted;
use Harness\Event\ReasoningDelta as ReasoningEvent;
use Harness\Event\StepEnded;
use Harness\Event\StepStarted;
use Harness\Event\TextDelta as TextEvent;
use Harness\Event\ToolCallReady;
use Harness\Event\ToolCallStarted;
use Harness\Event\ToolDecided;
use Harness\Event\ToolEnded;
use Harness\Event\ToolInputDelta as ToolInputEvent;
use Harness\Event\TurnEnded;
use Harness\Event\TurnStarted;
use Harness\Http\TransportException;
use Harness\Internal\EventQueue;
use Harness\Part\Text;
use Harness\Part\ToolCall;
use Harness\Part\ToolResult;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * A conversation with a model and its tools. `turn()` takes a user message (or the answers to a
 * turn that ended awaiting input, or a `Resume` of an interrupted reply) and yields the turn's
 * events; `ended()` then says how it ended.
 * The run keeps every message in memory; `messages` and `pending` restore one in another process.
 *
 * A turn runs in its own coroutine, inside a new `\Scope` and its own `fiber\run()`, so it ends with
 * every coroutine it started finished. Iterate it inside `fiber\run()`. A consumer that stops
 * iterating cancels the turn. Middleware is applied in array order, outermost first.
 */
final class Run
{
    /** @var list<Message> */
    private array $messages;
    /** @var list<Pending> */
    private array $pending;
    /** @var list<ModelMiddleware|ToolMiddleware> */
    private readonly array $middleware;
    /** @var list<\Closure(Step): bool> */
    private readonly array $stop;
    private readonly LoggerInterface $log;
    private int $turns               = 0;
    private bool $running            = false;
    private bool $open               = false; // a turn() generator exists that has not finished or been released
    /** @var ?\WeakReference<\Generator> */
    private ?\WeakReference $generator = null; // that generator, to tell a dropped one from a kept one
    private ?\LogicException $misuse   = null; // the last turn's misuse exception, until turn() has thrown it
    private bool $cancelled            = false;
    private bool $interrupted          = false;
    /** The interrupted reply, as delivered when the turn's model stream stopped. */
    private ?Message $partial  = null;
    /** @var list<Message> user messages given to interject() to steer, not yet landed */
    private array $steer = [];
    /** @var list<Message> user messages given to interject() to queue, not yet landed */
    private array $queue = [];
    /** The tool call this run's current turn is nested in, if any. */
    private ?Call $parentCall  = null;
    private ?Ended $ended      = null;
    /** @var \WeakMap<\Throwable, string> where an exception came from: 'model', 'tool' or 'middleware' */
    private \WeakMap $origin;
    /** @var array<string, Tool> the tools of the current step, by name */
    private array $stepTools = [];
    /** @var array<string, true>|null the tool names the model was offered this step, after middleware; null: all */
    private ?array $offered = null;

    /**
     * @param list<ModelMiddleware|ToolMiddleware> $middleware outermost first
     * @param list<\Closure(Step): bool>|null      $stop       OR'd; null means `[Stop::maxSteps(20)]`
     * @param list<Message>                        $messages   the conversation so far
     * @param list<Pending>                        $pending    the calls the last turn left waiting
     */
    public function __construct(
        public readonly Model $model,
        public readonly ToolSource $tools,
        public readonly ?string $system = null,
        public readonly mixed $context = null,
        array $middleware = [],
        ?array $stop = null,
        ?LoggerInterface $log = null,
        public readonly Options $options = new Options(),
        array $messages = [],
        array $pending = [],
    ) {
        foreach ($middleware as $m) {
            if (!$m instanceof ModelMiddleware && !$m instanceof ToolMiddleware) {
                throw new \InvalidArgumentException('Middleware must implement ModelMiddleware or ToolMiddleware, got ' . \get_debug_type($m));
            }
        }
        $stop ??= [Stop::maxSteps(20)];
        foreach ($stop as $s) {
            if (!$s instanceof \Closure) {
                throw new \InvalidArgumentException('Stop predicates are closures fn (Step $step): bool, got ' . \get_debug_type($s));
            }
        }
        foreach ($messages as $m) {
            if (!$m instanceof Message) {
                throw new \InvalidArgumentException('messages must be Message objects, got ' . \get_debug_type($m));
            }
        }
        foreach ($pending as $p) {
            if (!$p instanceof Pending) {
                throw new \InvalidArgumentException('pending must be Pending objects, got ' . \get_debug_type($p));
            }
        }
        $this->middleware = \array_values($middleware);
        $this->stop       = \array_values($stop);
        $this->log        = $log ?? new NullLogger();
        $this->messages   = \array_values($messages);
        $this->pending    = \array_values($pending);
        $this->origin     = new \WeakMap();
        $this->checkPending();
    }

    /**
     * A new Run with this one's configuration and a copy of its messages, or the `$messages` and
     * `$pending` given (a restored conversation, validated as by the constructor).
     * `Agents\AgentTool` runs a fork per call, so every call starts from the same context, and
     * restores a paused child with the messages and pending calls it kept.
     *
     * @param list<Message>|null $messages null: a copy of this run's
     * @param list<Pending>      $pending
     */
    public function fork(?array $messages = null, array $pending = []): self
    {
        if (null === $messages && [] !== $this->pending) {
            throw new \LogicException('Cannot fork a run that awaits input; pass the messages and pending calls to restore');
        }

        return new self($this->model, $this->tools, $this->system, $this->context, $this->middleware, $this->stop, $this->log, $this->options, $messages ?? $this->messages, $pending);
    }

    /**
     * Runs one turn and yields its events, the last being `TurnEnded`. `$input` is a user message;
     * after a turn that ended `AwaitingInput`, one `Answer` per pending call; after one that ended
     * `Interrupted`, a `Resume` with the edited reply, which the model continues (valid only when
     * the run's last message is a user message). `$parentCall` is the
     * tool call this run is nested in (`Agents\AgentTool` passes it): events then carry its id as
     * `parent`, and cancelling the outer run cancels this turn too. Must be iterated
     * inside `fiber\run()`. Delivery is synchronous: the turn goes on after an event only once the
     * consumer asks for the next one. Breaking out of the loop cancels the turn. A `\LogicException` (misuse,
     * such as an option the provider cannot honour) is rethrown from the iteration after `TurnEnded`,
     * or from the `break` or release that leaves the generator there, in or after the run. Once
     * `TurnEnded` is out the turn's work is done: the generator may be kept and finished later. A
     * turn left before `TurnEnded` is cancelled: it finishes what it was doing, `ended()` tells how
     * that went (`Cancelled`, or `Failed` with the error in `Ended::$error` when the step it was in
     * failed first), and nothing is rethrown. The next turn may start once the generator has
     * finished or been released: not from inside the `TurnEnded` handler.
     *
     * @param Message|Resume|list<Answer> $input
     *
     * @return \Generator<int, Event>
     */
    public function turn(Message|Resume|array $input, ?Call $parentCall = null): \Generator
    {
        // Checked and set here, at the call, not at the first iteration: a generator runs nothing until then.
        if ($this->isRunning()) {
            throw new \LogicException('A turn is already running on this Run; finish iterating it first');
        }
        if ($this->open && null !== $this->generator?->get()) {
            throw new \LogicException("The previous turn's generator is still open; exhaust it (TurnEnded is its last event, a misuse exception follows) or release it before starting a new turn");
        }
        $answers           = $this->checkInput($input);
        $this->running     = true; // from here isRunning(): cancel() and interject() reach this turn before its first event
        $this->misuse      = null;
        $this->cancelled   = false;
        $this->interrupted = false;
        $this->partial     = null;
        $this->steer       = [];
        $this->queue       = [];
        $this->parentCall  = $parentCall;
        $this->ended       = null;
        $generator         = $this->events($input, $answers, $parentCall?->id);
        $this->open        = true;
        $this->generator   = \WeakReference::create($generator);

        return $generator;
    }

    /** True when the turn's generator was dropped before its first iteration: nothing of it ran, and the Run is free again. */
    private function abandoned(): bool
    {
        return $this->open && null === $this->generator?->get();
    }

    /**
     * @param list<Answer> $answers
     *
     * @return \Generator<int, Event>
     */
    private function events(Message|Resume|array $input, array $answers, ?string $parent): \Generator
    {
        $turn  = ++$this->turns;
        $queue = new EventQueue();

        $globals = [$_GET, $_POST, $_COOKIE, $_FILES, $_SERVER, $_REQUEST];
        try {
            $task = go(fn () => (new \Scope())->run(function () use ($globals, $input, $answers, $turn, $parent, $queue) {
                // A new scope may start with empty superglobals; the turn sees its creator's.
                [$_GET, $_POST, $_COOKIE, $_FILES, $_SERVER, $_REQUEST] = $globals;
                try {
                    return run(fn () => $this->loop($input, $answers, $turn, $parent, $queue));
                } finally {
                    $queue->close();
                }
            }));
        } catch (\Throwable $e) {
            // Typically fiber\NotInRunException: the turn never started.
            $this->running = false;
            $this->open    = false;
            throw $e;
        }
        $event    = null;
        $finished = false;
        try {
            while (($event = $queue->next()) !== null) {
                yield $event;
            }
            await($task);
            $finished = true;
            $this->rethrow();
        } finally {
            $this->open = false;
            if (!$queue->isClosed()) {
                $this->cancel();
            }
            $queue->detach();
            if ($event instanceof TurnEnded && !$finished) {
                // the host left the loop at TurnEnded: the turn's misuse exception surfaces from the
                // break or the release, inside a run or after it, never from fiber\run() itself
                if (null !== current()) {
                    try {
                        await($task);
                    } catch (\FiberError $e) {
                        if (\PHP_VERSION_ID >= 80400) {
                            throw $e;
                        }
                        // PHP 8.3 forbids a fiber switch while the generator is destroyed (a `break`
                        // releases it); the misuse exception was recorded before TurnEnded, and the
                        // task finishes on its own inside the host's fiber\run()
                    }
                }
                $this->rethrow();
            }
        }
    }

    /** Throws the last turn's misuse exception, once. */
    private function rethrow(): void
    {
        $misuse = $this->misuse;
        if (null !== $misuse) {
            $this->misuse = null;
            throw $misuse;
        }
    }

    /** How the last turn ended. Throws while a turn runs or before the first. */
    public function ended(): Ended
    {
        if ($this->isRunning()) {
            throw new \LogicException('The turn is still running; ended() is available once its events are exhausted');
        }

        return $this->ended ?? throw new \LogicException('No turn has run yet');
    }

    /**
     * Asks the running turn to stop: the model stream is abandoned (the transport sees the turn's
     * `Cancel` signal within its poll interval, 250 ms for `Http\StreamTransport`), tool calls not
     * yet started get a "cancelled" error result, running ones see `Call::isCancelled()` and one
     * that still asks for input gets that error result instead of pausing the turn, nested runs
     * are cancelled with it. The turn ends `Reason::Cancelled`, without the partial assistant
     * message. Has no effect when no turn is running.
     */
    public function cancel(): void
    {
        if ($this->isRunning()) {
            $this->cancelled = true;
        }
    }

    /**
     * Stops the running turn as `cancel()` does, but it ends `Reason::Interrupted`, and when the
     * model was streaming, `Ended::$partial` holds its reply as delivered so far (text as
     * streamed, reasoning, the complete tool calls). The partial is not in `messages()`: the host
     * edits it and continues it with `turn(new Resume($edited))`. Has no effect when no turn is
     * running.
     */
    public function interrupt(): void
    {
        if ($this->isRunning()) {
            $this->interrupted = true;
            $this->cancelled   = true;
        }
    }

    /**
     * Gives the running turn a user message, landing with an `Interjected` event. `Steer`: at the
     * next step boundary, after the step's tool results and before the next model call; the step's
     * tool calls that have not started yet are skipped, each with the error result "Skipped: the
     * user sent a message", while running ones finish, and a reply without tool calls does not end
     * the turn while one waits. `Queue`: when the turn would otherwise end `Done`, starting another
     * step with it, one queued message per step. Several land in the order given. Those that cannot
     * land before the turn ends (it stopped, paused, failed or was cancelled) are in
     * `Ended::$queued`, steered ones first. Throws when no turn is running: start one with `turn()`.
     */
    public function interject(Message $user, Delivery $delivery = Delivery::Steer): void
    {
        if (Role::User !== $user->role) {
            throw new \InvalidArgumentException('An interjection is a user message');
        }
        foreach ($user->parts as $part) {
            if ($part instanceof ToolResult) {
                throw new \InvalidArgumentException('An interjection holds no ToolResult: tool results are the run\'s to append');
            }
        }
        if (!$this->isRunning()) {
            throw new \LogicException('No turn is running to interject in; start one with turn()');
        }
        if (Delivery::Steer === $delivery) {
            $this->steer[] = $user;
        } else {
            $this->queue[] = $user;
        }
    }

    /**
     * True from `turn()` until the turn's last event, `TurnEnded`, is emitted: while it is,
     * `cancel()`, `interrupt()` and `interject()` have an effect and `ended()` throws. In the
     * `TurnEnded` handler the turn is over: `ended()` works and an interjection has nowhere to land.
     * A turn whose generator is dropped before its first iteration never ran: the Run is free again.
     */
    public function isRunning(): bool
    {
        return $this->running && !$this->abandoned();
    }

    /** True while a running turn has been cancelled or interrupted, directly or through the run it is nested in. */
    public function isCancelled(): bool
    {
        return $this->isRunning() && ($this->cancelled || ($this->parentCall?->isCancelled() ?? false));
    }

    /** @return list<Message> every message of the conversation */
    public function messages(): array
    {
        return $this->messages;
    }

    /**
     * @param Message|Resume|list<Answer> $input
     *
     * @return array<string, Answer>
     */
    private function checkInput(Message|Resume|array $input): array
    {
        $ids = \array_map(static fn (Pending $p) => $p->call->id, $this->pending);
        if ($input instanceof Resume) {
            if ([] !== $this->pending) {
                throw new \LogicException('The run awaits input for tool calls [' . \implode(', ', $ids) . ']; pass one Answer per call to turn(), not a Resume');
            }
            $last = [] === $this->messages ? null : $this->messages[\count($this->messages) - 1];
            if (Role::User !== $last?->role) {
                throw new \LogicException('A Resume continues the reply to the last message, which must be a user message; this run\'s last message is ' . (null === $last ? 'missing' : 'an assistant message') . '. An interrupted reply is in Ended::$partial, never in messages()');
            }

            return [];
        }
        if ($input instanceof Message) {
            if (Role::User !== $input->role) {
                throw new \InvalidArgumentException('A turn starts from a user message');
            }
            if ([] !== $this->pending) {
                throw new \LogicException('The run awaits input for tool calls [' . \implode(', ', $ids) . ']; pass one Answer per call to turn()');
            }

            return [];
        }
        if ([] === $this->pending) {
            throw new \LogicException('Nothing awaits input; start a turn with a user Message');
        }
        $answers = [];
        foreach ($input as $a) {
            if (!$a instanceof Answer) {
                throw new \InvalidArgumentException('turn() takes a Message or a list of Answer, got ' . \get_debug_type($a));
            }
            if (isset($answers[$a->callId])) {
                throw new \InvalidArgumentException("Two answers for tool call {$a->callId}");
            }
            $answers[$a->callId] = $a;
        }
        $given = \array_keys($answers);
        if ([] !== \array_diff($ids, $given) || [] !== \array_diff($given, $ids)) {
            throw new \InvalidArgumentException('Answer every pending tool call exactly once: pending [' . \implode(', ', $ids) . '], answered [' . \implode(', ', $given) . ']');
        }
        foreach ($this->pending as $p) {
            Call::checkAnswers($p->call->id, $p->needs, $answers[$p->call->id]->answers);
        }

        return $answers;
    }

    /** The pending calls must be exactly the unanswered calls of the last assistant message. */
    private function checkPending(): void
    {
        $unanswered = [];
        foreach ($this->messages as $m) {
            foreach ($m->parts as $part) {
                if ($part instanceof ToolCall) {
                    $unanswered[$part->id] = true;
                } elseif ($part instanceof ToolResult) {
                    unset($unanswered[$part->callId]);
                }
            }
        }
        $pending = \array_map(static fn (Pending $p) => $p->call->id, $this->pending);
        $open    = \array_keys($unanswered);
        if ([] !== \array_diff($open, $pending) || [] !== \array_diff($pending, $open)) {
            throw new \InvalidArgumentException('The messages leave tool calls [' . \implode(', ', $open) . '] without results, but pending lists [' . \implode(', ', $pending) . ']; pass the Pending list the last turn ended with');
        }
    }

    /** @param array<string, Answer> $answers */
    private function loop(Message|Resume|array $input, array $answers, int $turn, ?string $parent, EventQueue $queue): void
    {
        $emit    = $queue->push(...);
        $cancel  = new Cancel($this->isCancelled(...));
        $finish  = null;
        $start   = \count($this->messages);
        $usage   = new Usage();
        $retries = 0;
        $pending = [];
        $reason  = Reason::Done;
        $error   = null;
        $kind    = null;
        // The messages up to $complete are whole steps; a failure discards the rest (see Ended).
        $complete = $start;
        $resuming = \is_array($input);
        // The edited reply the first step continues; it joins messages() once that step completed.
        $seed = $input instanceof Resume ? $input->message : null;
        $emit(new TurnStarted($turn, $parent));
        try {
            if ($input instanceof Message) {
                $this->messages[] = $input;
                $complete         = \count($this->messages);
            } elseif (\is_array($input)) {
                $emit(new StepStarted($turn, $parent, 0));
                $this->stepTools     = $this->readTools();
                $this->offered       = null;
                [$results, $pending] = $this->runCalls(\array_map(static fn (Pending $p) => $p->call, $this->pending), $answers, [], $turn, $parent, $emit, $retries);
                $this->pending       = [];
                if ([] !== $results) {
                    $this->messages[] = new Message(Role::User, $results);
                }
                $complete = \count($this->messages);
                $resuming = false;
                $emit(new StepEnded($turn, $parent, 0));
                $this->checkRetries($retries, $results);
                if ([] !== $pending) {
                    $reason = Reason::AwaitingInput;
                }
            }
            for ($n = 1; Reason::AwaitingInput !== $reason; ++$n) {
                if ($this->isCancelled()) {
                    $reason = Reason::Cancelled;
                    break;
                }
                if (null === $seed) {
                    // The step boundary: steering lands after the last step's results.
                    while ([] !== $this->steer) {
                        $this->messages[] = $user = \array_shift($this->steer);
                        $complete         = \count($this->messages);
                        $emit(new Interjected($turn, $parent, $user, Delivery::Steer));
                    }
                }
                $emit(new StepStarted($turn, $parent, $n));
                $this->stepTools = $this->readTools();
                $this->offered   = null;
                $specs           = \array_values(\array_map(static fn (Tool $t) => $t->spec(), $this->stepTools));
                $prompt          = null === $seed
                    ? new Prompt($this->system, $this->messages, $specs, $this->options, $cancel)
                    : new Prompt($this->system, [...$this->messages, $seed], $specs, $this->options, $cancel, continue: true);
                $reply = $this->modelStep($prompt, $turn, $parent, $emit, $seed);
                $seed  = null;
                if (null === $reply) {
                    $emit(new StepEnded($turn, $parent, $n));
                    $reason = Reason::Cancelled;
                    break;
                }
                [$message, $stepUsage, $invalid, $finish] = $reply;
                $usage                                    = $usage->plus($stepUsage);
                $this->messages[]                         = $message;
                $calls                                    = \array_values(\array_filter($message->parts, static fn (Part $p) => $p instanceof ToolCall));
                $results                                  = [];
                if ([] === $calls) {
                    $complete = \count($this->messages);
                    $emit(new StepEnded($turn, $parent, $n));
                    if ([] === $this->steer) {
                        if ([] === $this->queue) {
                            $reason = Reason::Done;
                            break;
                        }
                        // The turn would end Done: the next queued message starts another step.
                        $this->messages[] = $user = \array_shift($this->queue);
                        $complete         = \count($this->messages);
                        $emit(new Interjected($turn, $parent, $user, Delivery::Queue));
                    }
                } else {
                    [$results, $pending] = $this->runCalls($calls, [], $invalid, $turn, $parent, $emit, $retries);
                    if ([] !== $results) {
                        $this->messages[] = new Message(Role::User, $results);
                    }
                    $complete = \count($this->messages);
                    $emit(new StepEnded($turn, $parent, $n));
                    $this->checkRetries($retries, $results);
                    if ([] !== $pending) {
                        $reason = Reason::AwaitingInput;
                        break;
                    }
                }
                if ($this->isCancelled()) {
                    $reason = Reason::Cancelled;
                    break;
                }
                $step = new Step($n, $message, $calls, $results, $stepUsage, $usage);
                foreach ($this->stop as $predicate) {
                    try {
                        $hit = $predicate($step);
                    } catch (\Throwable $e) {
                        throw $this->mark($e, 'middleware'); // host code, like a middleware: not the model's fault
                    }
                    if ($hit) {
                        $reason = Reason::Stopped;
                        break 2;
                    }
                }
            }
        } catch (\Throwable $e) {
            $reason = Reason::Failed;
            $error  = $e;
            $kind   = match (true) {
                $e instanceof ModelException                 => $e->kind,
                $e instanceof TransportException             => ErrorKind::TransportError,
                $e instanceof ToolRetriesExceeded            => ErrorKind::ToolRetriesExceeded,
                ($this->origin[$e] ?? null) === 'middleware' => ErrorKind::MiddlewareError,
                ($this->origin[$e] ?? null) === 'tool'       => ErrorKind::ToolError,
                default                                      => ErrorKind::ModelError,
            };
            $this->log->error('Turn {turn} failed: {message}', ['turn' => $turn, 'message' => $e->getMessage(), 'exception' => $e, 'kind' => $kind->value]);
            // The step in progress is discarded: its assistant message, the results of its calls.
            $this->messages = \array_slice($this->messages, 0, $complete);
            if ($resuming) {
                $pending = $this->pending;  // the answered calls did not finish: they still await input
            }
        }
        $partial = null;
        if (Reason::Cancelled === $reason && $this->interrupted) {
            $reason  = Reason::Interrupted;
            $partial = $this->partial;
            $finish  = null;
        }
        $this->pending       = $pending;
        $this->ended         = new Ended($reason, \array_slice($this->messages, $start), $pending, $usage, $error, $kind, $finish, $partial, [...$this->steer, ...$this->queue]);
        $this->steer         = [];
        $this->queue         = [];
        if ([] !== $pending) {
            $emit(new InputRequested($turn, $parent, $pending));
        }
        $this->running = false; // over before the host sees TurnEnded: ended() works in its handler, interject() throws
        $this->misuse  = $error instanceof \LogicException ? $error : null; // thrown by turn() once the host is past TurnEnded
        $queue->push(new TurnEnded($turn, $parent, $reason, $usage, $kind, $finish), wait: false); // the host may keep the generator: nothing waits on it
    }

    /**
     * One model call, continuing `$seed` when given. Returns the assistant message, its usage, the
     * invalid tool inputs and the finish reason, or null when the turn was cancelled while it
     * streamed (the partial message is discarded, or kept for `Ended::$partial` on an interrupt).
     *
     * @return array{0: Message, 1: Usage, 2: array<string, string>, 3: FinishReason}|null
     */
    private function modelStep(Prompt $prompt, int $turn, ?string $parent, \Closure $emit, ?Message $seed): ?array
    {
        $id = 'msg_' . \bin2hex(\random_bytes(8));
        $emit(null === $seed ? new MessageStarted($turn, $parent, $id) : new MessageResumed($turn, $parent, $id));
        $acc = new Accumulator($seed);
        try {
            foreach ($this->modelChain(0, $prompt) as $delta) {
                if (!$delta instanceof Delta) {
                    throw $this->mark(new \LogicException('A middleware yielded ' . \get_debug_type($delta) . ', not a Harness\Delta'), 'middleware');
                }
                try {
                    $acc->add($delta);
                } catch (\LogicException $e) {
                    throw $this->mark($e, 'middleware');
                }
                match (true) {
                    $delta instanceof Delta\TextDelta      => $emit(new TextEvent($turn, $parent, $id, $delta->text)),
                    $delta instanceof Delta\ReasoningDelta => $emit(new ReasoningEvent($turn, $parent, $id, $delta->text)),
                    $delta instanceof Delta\ToolCallStart  => $emit(new ToolCallStarted($turn, $parent, $delta->id, $delta->name)),
                    $delta instanceof Delta\ToolInputDelta => $emit(new ToolInputEvent($turn, $parent, $delta->id, $delta->json)),
                    $delta instanceof Delta\ToolCallEnd    => $emit(new ToolCallReady($turn, $parent, $delta->id, ($c = $acc->toolCall($delta->id))->name, $c->input)),
                    default                                => null,
                };
                if ($this->isCancelled()) {
                    $this->partial = $acc->partial();

                    return null;
                }
            }
        } catch (Cancelled $e) {
            if ($this->isCancelled()) {
                $this->partial = $acc->partial();

                return null;
            }
            throw $e;
        } catch (\Throwable $e) {
            if (!isset($this->origin[$e]) && !$e instanceof ModelException && !$e instanceof TransportException) {
                $this->mark($e, 'middleware');
            }
            throw $e;
        }
        $finish  = $acc->finish() ?? throw new ModelException(ErrorKind::ModelError, 'The model stream ended without a Finish delta');
        $message = $acc->message();
        $invalid = [];
        foreach ($message->parts as $part) {
            if ($part instanceof ToolCall && ($why = $acc->invalidInput($part->id)) !== null) {
                $invalid[$part->id] = $why;
            }
        }
        $emit(new MessageEnded($turn, $parent, $id, $message, $acc->usage(), $finish));

        return [$message, $acc->usage(), $invalid, $finish];
    }

    /** @return iterable<Delta> */
    private function modelChain(int $i, Prompt $prompt): iterable
    {
        for (; $i < \count($this->middleware); ++$i) {
            if ($this->middleware[$i] instanceof ModelMiddleware) {
                return $this->middleware[$i]->stream($prompt, fn (Prompt $p): iterable => $this->modelChain($i + 1, $p));
            }
        }

        return $this->callModel($prompt);
    }

    /** @return \Generator<int, Delta> */
    private function callModel(Prompt $prompt): \Generator
    {
        // What the model may call: a middleware may have shaped the list.
        $this->offered = [];
        foreach ($prompt->tools as $spec) {
            $this->offered[$spec->name] = true;
        }
        // Validates this call's raw stream, so a fault in the step's accumulator is a middleware's. Per
        // call: a middleware may call the model more than once in a step (#113).
        $shadow = new Accumulator($prompt->continue ? $prompt->messages[\count($prompt->messages) - 1] : null);
        try {
            foreach ($this->model->stream($prompt) as $delta) {
                if (!$delta instanceof Delta) {
                    throw new \LogicException('A model yielded ' . \get_debug_type($delta) . ', not a Harness\Delta');
                }
                $shadow->add($delta); // a malformed sequence is the provider's fault; the middleware chain has not seen it yet
                yield $delta;
            }
        } catch (\Throwable $e) {
            throw $this->mark($e, 'model');
        }
    }

    private function toolChain(int $i, ToolCall $call, Call $context): Result
    {
        for (; $i < \count($this->middleware); ++$i) {
            if ($this->middleware[$i] instanceof ToolMiddleware) {
                return $this->middleware[$i]->call($call, $context, fn (ToolCall $c, Call $ctx): Result => $this->toolChain($i + 1, $c, $ctx));
            }
        }
        $tool = $this->stepTool($call->name);
        if (null === $tool) {
            $names = \array_keys(null === $this->offered ? $this->stepTools : \array_intersect_key($this->stepTools, $this->offered));
            throw $this->mark(new Retry("Unknown tool '{$call->name}'; the tools are: " . \implode(', ', $names)), 'tool');
        }
        try {
            return $tool->call($call->input, $context);
        } catch (\Throwable $e) {
            throw $this->mark($e, 'tool');
        }
    }

    /** The step's tool of that name, when the model was offered it. */
    private function stepTool(string $name): ?Tool
    {
        return null === $this->offered || isset($this->offered[$name]) ? $this->stepTools[$name] ?? null : null;
    }

    /** @return array<string, Tool> */
    private function readTools(): array
    {
        $tools = [];
        foreach ($this->tools->tools() as $tool) {
            if (!$tool instanceof Tool) {
                throw new \LogicException(\get_debug_type($this->tools) . '::tools() yielded ' . \get_debug_type($tool) . ', not a Harness\Tool');
            }
            $name = $tool->spec()->name;
            if (isset($tools[$name])) {
                throw new \LogicException("Two tools are named '$name'");
            }
            $tools[$name] = $tool;
        }

        return $tools;
    }

    /**
     * Runs the tool calls of a step: the read-only ones together, then the others one at a time, in
     * the model's order. Returns the results in the model's order and the calls left pending.
     *
     * @param list<ToolCall>        $calls
     * @param array<string, Answer> $answers
     * @param array<string, string> $invalid call id => why its input was rejected
     *
     * @return array{0: list<ToolResult>, 1: list<Pending>}
     */
    private function runCalls(array $calls, array $answers, array $invalid, int $turn, ?string $parent, \Closure $emit, int &$retries): array
    {
        // Calls that cannot run (malformed input, unknown tool) have no side effects either.
        $together = fn (ToolCall $c): bool => isset($invalid[$c->id]) || null === $this->stepTool($c->name) || $this->stepTool($c->name)->spec()->hints->readOnly;
        // A closure, not fn: $retries is shared by reference with every call's fiber.
        $start = function (ToolCall $call) use ($answers, $invalid, $turn, $parent, $emit, &$retries): object {
            return go(function () use ($call, $answers, $invalid, $turn, $parent, $emit, &$retries) {
                return $this->runCall($call, $answers[$call->id] ?? null, $invalid[$call->id] ?? null, $turn, $parent, $emit, $retries);
            });
        };
        $tasks    = [];
        foreach ($calls as $i => $call) {
            if ($together($call)) {
                $tasks[$i] = $start($call);
            }
        }
        $outcomes = await_all($tasks);
        foreach ($calls as $i => $call) {
            if (!isset($tasks[$i])) {
                $outcomes[$i] = await($start($call));
            }
        }
        \ksort($outcomes);
        $results = [];
        $pending = [];
        foreach ($outcomes as $outcome) {
            if ($outcome instanceof Pending && $this->isCancelled()) { // asked after cancel(): the turn ends Cancelled with every call answered, not AwaitingInput
                $result = new Result([new Text('Cancelled while asking for input')], error: true);
                $emit(new ToolEnded($turn, $parent, $outcome->call->id, $result));
                $outcome = new ToolResult($outcome->call->id, $result->content, true);
            }
            if ($outcome instanceof Pending) {
                $pending[] = $outcome;
            } else {
                $results[] = $outcome;
            }
        }

        return [$results, $pending];
    }

    private function runCall(ToolCall $call, ?Answer $answer, ?string $invalid, int $turn, ?string $parent, \Closure $emit, int &$retries): ToolResult|Pending
    {
        if ($this->isCancelled() || [] !== $this->steer) {
            $result = new Result([new Text($this->isCancelled() ? 'Cancelled before it ran' : 'Skipped: the user sent a message')], error: true);
            $emit(new ToolEnded($turn, $parent, $call->id, $result));

            return new ToolResult($call->id, $result->content, true);
        }
        if (null !== $invalid) {
            ++$retries;
            $result = new Result([new Text($invalid)], error: true);
            $emit(new ToolEnded($turn, $parent, $call->id, $result));

            return new ToolResult($call->id, $result->content, true);
        }
        $state  = null;
        $denied = [];
        if (null !== $answer) {
            foreach ($this->pending as $p) {
                if ($p->call->id === $call->id) {
                    $state = $p->state;
                    foreach ($p->needs as $need) {
                        $a = $answer->answers[$need->id];
                        if ($a instanceof Decision) {
                            $emit(new ToolDecided($turn, $parent, $call->id, $need->id, $a));
                        }
                        if ($need instanceof Approval && !$a->allowed) {
                            $denied[] = $a->reason;
                        }
                    }
                }
            }
        }
        // State means "call me back with the answer, whatever it is": a tool that asked without
        // state is not called again when an approval was denied (see Approval).
        if ([] !== $denied && null === $state) {
            $result = new Result([new Text('Denied: ' . \implode('; ', $denied))], error: true);
            $emit(new ToolEnded($turn, $parent, $call->id, $result));

            return new ToolResult($call->id, $result->content, true);
        }
        $context = new Call(
            $call->id,
            $this,
            $this->context,
            $this->stepTool($call->name)?->spec(),
            $call,
            $turn,
            $parent,
            $emit,
            $answer->answers ?? [],
            $state,
        );
        try {
            $result = $this->toolChain(0, $call, $context);
        } catch (Retry $e) {
            ++$retries;
            $result = new Result([new Text('' === $e->getMessage() ? 'Retry' : $e->getMessage())], error: true);
            $emit(new ToolEnded($turn, $parent, $call->id, $result));

            return new ToolResult($call->id, $result->content, true);
        } catch (\Throwable $e) {
            if (($this->origin[$e] ?? null) !== 'tool') {
                throw $this->mark($e, 'middleware');
            }
            if ($e instanceof \LogicException) {
                throw $e;   // misuse: an error result would have the model retry it forever
            }
            $this->log->error('Tool {name} ({id}) threw {class}: {message}', ['name' => $call->name, 'id' => $call->id, 'class' => $e::class, 'message' => $e->getMessage(), 'exception' => $e]);
            $emit(new ToolEnded($turn, $parent, $call->id, $e));

            return new ToolResult($call->id, [new Text('' === $e->getMessage() ? $e::class : $e->getMessage())], true);
        }
        if (null !== $context->pending()) {
            return $context->pending();
        }
        $emit(new ToolEnded($turn, $parent, $call->id, $result));

        return new ToolResult($call->id, $result->content, $result->error);
    }

    /**
     * Correctable failures count IN A ROW: a step in which a tool call succeeded is progress, and starts the
     * count again. A model going round in circles still fails the turn; a long turn with the odd mistake
     * spread over hundreds of calls does not (a total per turn ended such turns for being long, not for
     * being stuck).
     *
     * @param list<ToolResult> $results the step's results
     */
    private function checkRetries(int &$retries, array $results): void
    {
        foreach ($results as $r) {
            if (!$r->error) {
                $retries = 0;

                return;
            }
        }
        if ($retries > $this->options->toolRetries) {
            throw new ToolRetriesExceeded("The model made $retries correctable tool errors in a row; Options::\$toolRetries allows {$this->options->toolRetries}");
        }
    }

    private function mark(\Throwable $e, string $origin): \Throwable
    {
        $this->origin[$e] ??= $origin;

        return $e;
    }
}
