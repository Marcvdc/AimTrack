<?php

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Enums\MessageStatus;
use Laravel\Ai\Migrations\AiMigration;

/**
 * laravel/ai 1.x bewaart een beurt in `steps` en `status` in plaats van in `tool_calls`,
 * `tool_results` en `approval_state`. Afgeleid van de backfill in de upgrade guide van
 * laravel/ai, met één verschil: de oude kolommen en `meta` blijven ongewijzigd staan. Een
 * rollback zet alleen de code terug (docs/operations.md, "Migraties: alleen additief"), en
 * laravel/ai 0.11 moet dan op dit schema kunnen blijven schrijven en lezen.
 */
return new class extends AiMigration
{
    public function up(): void
    {
        $table = $this->messagesTable();

        Schema::connection($this->getConnection())->table($table, function (Blueprint $blueprint): void {
            $blueprint->longText('steps')->nullable();
            $blueprint->string('status', 25)->default(MessageStatus::Completed->value);
            $blueprint->text('tool_calls')->nullable()->change();
            $blueprint->text('tool_results')->nullable()->change();
            $blueprint->dropIndex('participant_index');
            $blueprint->index(['participant_type', 'participant_id', 'agent'], 'participant_index');
        });

        $this->query()->where('role', 'user')->update(['steps' => '[]']);

        $this->query()
            ->select('conversation_id')
            ->distinct()
            ->orderBy('conversation_id')
            ->chunk(100, function (Collection $conversations): void {
                foreach ($conversations as $conversation) {
                    $this->backfill($conversation->conversation_id);
                }
            });
    }

    public function down(): void
    {
        $this->query()->whereNull('tool_calls')->update(['tool_calls' => '[]']);
        $this->query()->whereNull('tool_results')->update(['tool_results' => '[]']);

        Schema::connection($this->getConnection())->table($this->messagesTable(), function (Blueprint $blueprint): void {
            $blueprint->dropIndex('participant_index');
            $blueprint->index(['participant_type', 'participant_id'], 'participant_index');
            $blueprint->text('tool_calls')->nullable(false)->change();
            $blueprint->text('tool_results')->nullable(false)->change();
            $blueprint->dropColumn(['steps', 'status']);
        });
    }

    /**
     * Zet de antwoorden van één gesprek om naar stappen, met elk resultaat bij de aanroep die het opleverde.
     */
    private function backfill(string $conversationId): void
    {
        $rows = $this->query()
            ->where('conversation_id', $conversationId)
            ->where('role', 'assistant')
            ->orderBy('id')
            ->get();

        // Een resultaat kan op een latere rij staan dan de aanroep waar het bij hoort.
        $results = $rows->flatMap(fn (object $row): array => $this->decoded($row->tool_results))->keyBy('id');

        foreach ($rows as $row) {
            $calls = collect($this->decoded($row->tool_calls))
                ->filter(fn (array $call): bool => $results->has($call['id'] ?? ''))
                ->map(fn (array $call): array => [
                    ...$call,
                    'result' => $results[$call['id']]['result'] ?? null,
                    ...array_filter([
                        'denied' => $results[$call['id']]['denied'] ?? false,
                        'failed' => $results[$call['id']]['failed'] ?? false,
                    ]),
                ])
                ->values()
                ->all();

            $content = (string) $row->content;
            $reasoning = (string) ($this->decoded($row->meta)['reasoning'] ?? '');

            $steps = $calls !== [] && $content !== ''
                ? [$this->step('', $calls), $this->step($content, [], $reasoning)]
                : [$this->step($content, $calls, $reasoning)];

            $this->query()->where('id', $row->id)->update(['steps' => json_encode($steps, JSON_THROW_ON_ERROR)]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $calls
     * @return array<string, mixed>
     */
    private function step(string $content, array $calls = [], string $reasoning = ''): array
    {
        return [
            'content' => $content,
            'tool_calls' => $calls,
            'reasoning' => $reasoning,
            'replay_blocks' => [],
            'provider_tool_calls' => [],
        ];
    }

    /**
     * @return array<array-key, mixed>
     */
    private function decoded(?string $json): array
    {
        return is_array($decoded = json_decode($json ?? '', true)) ? $decoded : [];
    }

    private function query(): Builder
    {
        return DB::connection($this->getConnection())->table($this->messagesTable());
    }

    private function messagesTable(): string
    {
        return config('ai.conversations.tables.messages', 'agent_conversation_messages');
    }
};
