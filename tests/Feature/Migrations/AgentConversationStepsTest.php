<?php

declare(strict_types=1);

use App\Models\User;
use EslamRedaDiv\FilamentCopilot\Agent\CopilotAgent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Storage\DatabaseConversationStore;

/**
 * De migratie draait al bij het opzetten van de testdatabase. Met down() gaat het schema terug
 * naar dat van laravel/ai 0.11, zodat de test rijen in de oude vorm kan klaarzetten.
 */
function agentConversationStepsMigration(): object
{
    return require __DIR__.'/../../../database/migrations/2027_01_02_200000_add_steps_and_status_to_agent_conversation_messages_table.php';
}

/**
 * @param  array<string, mixed>  $attributes
 */
function insertLegacyAgentMessage(User $user, string $id, array $attributes): void
{
    DB::table('agent_conversation_messages')->insert([
        'id' => $id,
        'conversation_id' => 'gesprek-1',
        'participant_type' => Conversation::participantType($user),
        'participant_id' => $user->getKey(),
        'agent' => CopilotAgent::class,
        'attachments' => '[]',
        'tool_calls' => '[]',
        'tool_results' => '[]',
        'usage' => '[]',
        'meta' => '[]',
        'created_at' => now(),
        'updated_at' => now(),
        ...$attributes,
    ]);
}

beforeEach(function (): void {
    agentConversationStepsMigration()->down();

    $this->user = User::factory()->create();

    DB::table('agent_conversations')->insert([
        'id' => 'gesprek-1',
        'participant_type' => Conversation::participantType($this->user),
        'participant_id' => $this->user->getKey(),
        'title' => 'Oud gesprek',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
});

it('leest een gesprek van laravel/ai 0.11 na de migratie volledig terug', function (): void {
    $call = ['id' => 'call_1', 'name' => 'SessionLookupTool', 'arguments' => ['session_id' => 7]];

    insertLegacyAgentMessage($this->user, '01', ['role' => 'user', 'content' => 'Hoe ging sessie 7?']);
    insertLegacyAgentMessage($this->user, '02', [
        'role' => 'assistant',
        'content' => 'Sessie 7 ging goed.',
        'tool_calls' => json_encode([$call]),
        'tool_results' => json_encode([[...$call, 'result' => 'score 92']]),
        'meta' => json_encode(['provider' => 'anthropic', 'reasoning' => 'Eerst opzoeken.']),
    ]);

    agentConversationStepsMigration()->up();

    $messages = app(DatabaseConversationStore::class)->getLatestConversationMessages('gesprek-1', 10);

    expect($messages)->toHaveCount(4)
        ->and($messages[0]->content)->toBe('Hoe ging sessie 7?')
        ->and($messages[1])->toBeInstanceOf(AssistantMessage::class)
        ->and($messages[1]->toolCalls->first()->id)->toBe('call_1')
        ->and($messages[2])->toBeInstanceOf(ToolResultMessage::class)
        ->and($messages[2]->toolResults->first()->result)->toBe('score 92')
        ->and($messages[3]->content)->toBe('Sessie 7 ging goed.');

    $this->assertDatabaseHas('agent_conversation_messages', ['id' => '01', 'steps' => '[]']);

    $steps = json_decode(DB::table('agent_conversation_messages')->where('id', '02')->value('steps'), true);

    expect($steps[1]['reasoning'])->toBe('Eerst opzoeken.');
});

it('zet elk gesprek om en niet alleen het eerste', function (): void {
    insertLegacyAgentMessage($this->user, '01', ['role' => 'assistant', 'content' => 'Een.']);
    insertLegacyAgentMessage($this->user, '02', ['role' => 'assistant', 'content' => 'Twee.', 'conversation_id' => 'gesprek-2']);

    agentConversationStepsMigration()->up();

    $messages = app(DatabaseConversationStore::class)->getLatestConversationMessages('gesprek-2', 10);

    expect($messages->pluck('content')->all())->toBe(['Twee.']);
});

it('houdt een openstaande vraag van de coach beantwoordbaar', function (): void {
    $call = ['id' => 'call_1', 'name' => 'ask_user', 'arguments' => ['question' => 'Welk wapen?']];
    $blocks = [['type' => 'tool_use', 'id' => 'call_1', 'name' => 'ask_user', 'input' => ['question' => 'Welk wapen?']]];

    insertLegacyAgentMessage($this->user, '01', ['role' => 'user', 'content' => 'Help me.']);
    insertLegacyAgentMessage($this->user, '02', [
        'role' => 'assistant',
        'content' => 'Even een vraag.',
        'tool_calls' => json_encode([$call]),
        'meta' => json_encode(['provider' => 'anthropic', 'provider_content_blocks' => $blocks]),
        'approval_state' => json_encode(['pending' => ['call_1' => 'Welk wapen?']]),
    ]);

    agentConversationStepsMigration()->up();

    $store = app(DatabaseConversationStore::class);
    $pending = $store->pendingApprovalsFor('gesprek-1');

    expect($pending)->toHaveCount(1)
        ->and($pending[0]->id)->toBe('call_1')
        ->and($store->getLatestConversationMessages('gesprek-1', 10)[1]->replayBlocks)->toBe($blocks);

    $store->storeApprovalResults('gesprek-1', [new ToolResult('call_1', 'ask_user', $call['arguments'], 'Luchtpistool')]);

    expect($store->pendingApprovalsFor('gesprek-1'))->toBe([])
        ->and($store->getLatestConversationMessages('gesprek-1', 10)->last()->toolResults->first()->result)->toBe('Luchtpistool');
});

it('neemt een aanroep die 0.11 op twee rijen bewaarde maar één keer over', function (): void {
    $call = ['id' => 'call_1', 'name' => 'ask_user', 'arguments' => []];

    insertLegacyAgentMessage($this->user, '01', [
        'role' => 'assistant',
        'content' => '',
        'tool_calls' => json_encode([$call]),
        'tool_results' => json_encode([[...$call, 'result' => 'Luchtpistool']]),
        'approval_state' => json_encode(['pending' => []]),
    ]);
    insertLegacyAgentMessage($this->user, '02', ['role' => 'assistant', 'content' => 'Dank je.', 'tool_calls' => json_encode([$call])]);

    agentConversationStepsMigration()->up();

    $messages = app(DatabaseConversationStore::class)->getLatestConversationMessages('gesprek-1', 10);

    expect($messages->whereInstanceOf(AssistantMessage::class)->flatMap->toolCalls->pluck('id')->all())->toBe(['call_1'])
        ->and($messages->last()->content)->toBe('Dank je.');
});

it('koppelt een resultaat op een latere rij aan de juiste aanroep en laat onbeantwoorde aanroepen weg', function (): void {
    $beantwoord = ['id' => 'call_1', 'name' => 'AddTrainingGoalTool', 'arguments' => []];
    $open = ['id' => 'call_2', 'name' => 'AddTrainingGoalTool', 'arguments' => []];

    insertLegacyAgentMessage($this->user, '01', [
        'role' => 'assistant',
        'content' => '',
        'tool_calls' => json_encode([$beantwoord, $open]),
        'approval_state' => json_encode(['pending' => ['call_2' => 'Bevestig dit.']]),
    ]);
    insertLegacyAgentMessage($this->user, '02', [
        'role' => 'assistant',
        'content' => 'Geweigerd.',
        'tool_results' => json_encode([[...$beantwoord, 'result' => 'nee', 'denied' => true]]),
    ]);

    agentConversationStepsMigration()->up();

    $row = DB::table('agent_conversation_messages')->where('id', '01')->first();

    expect(json_decode($row->steps, true)[0]['tool_calls'])
        ->toBe([[...$beantwoord, 'result' => 'nee', 'denied' => true]])
        ->and($row->status)->toBe('completed');
});

it('laat de oude gegevens staan, zodat laravel/ai 0.11 na een rollback van de code blijft werken', function (): void {
    $calls = json_encode([['id' => 'call_1', 'name' => 'SessionLookupTool', 'arguments' => []]]);
    $meta = json_encode(['provider' => 'anthropic', 'reasoning' => 'Eerst opzoeken.']);

    insertLegacyAgentMessage($this->user, '01', ['role' => 'assistant', 'content' => 'Oud.', 'tool_calls' => $calls, 'meta' => $meta]);

    agentConversationStepsMigration()->up();

    // Zo schrijft 0.11: zonder steps en status.
    insertLegacyAgentMessage($this->user, '02', ['role' => 'assistant', 'content' => 'Na rollback.']);

    $this->assertDatabaseHas('agent_conversation_messages', ['id' => '01', 'tool_calls' => $calls, 'meta' => $meta]);
    $this->assertDatabaseHas('agent_conversation_messages', ['id' => '02', 'status' => 'completed']);
});

it('kan terug naar het oude schema, ook met rijen van laravel/ai 1.x', function (): void {
    agentConversationStepsMigration()->up();

    CopilotAgent::fake(['Antwoord.']);
    app(CopilotAgent::class)->forPanel('admin')->forTenant(null)->withTools([])->forUser($this->user)->prompt('Vraag');

    agentConversationStepsMigration()->down();

    expect(Schema::hasColumn('agent_conversation_messages', 'steps'))->toBeFalse()
        ->and(DB::table('agent_conversation_messages')->pluck('tool_calls')->unique()->all())->toBe(['[]']);

    agentConversationStepsMigration()->up();
});
