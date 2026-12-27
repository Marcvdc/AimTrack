<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Ai\AiKeyResolver;
use Closure;
use Illuminate\Http\Request;
use Laravel\Ai\AiManager;
use Symfony\Component\HttpFoundation\Response;

class InjectUserAnthropicKey
{
    public function __construct(private readonly AiKeyResolver $resolver) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('copilot/stream')) {
            return $next($request);
        }

        $user = $request->user();
        $key = $user instanceof User ? $this->resolver->forUser($user) : null;

        // Geen serverbrede fallback (#239): laravel/ai leest standaard ANTHROPIC_API_KEY,
        // dus zonder key van de gebruiker of de vereniging maken we de key expliciet leeg.
        config(['ai.providers.anthropic.key' => filled($key) ? $key : null]);
        // Veiligheidsnet: forceer herresolve mocht laravel/ai de provider al hebben opgebouwd.
        app(AiManager::class)->forgetInstance('anthropic');

        return $next($request);
    }
}
