<div class="aimtrack-wizard-board-note" style="display: flex; flex-direction: column; gap: 16px; min-width: 0;">
    <div style="display: flex; align-items: flex-start; gap: 10px; padding: 14px; border: 1px dashed var(--at-line); border-radius: var(--at-r-md); background: var(--at-bg);">
        <span style="color: var(--at-accent); font-size: 1.0625rem; line-height: 1.2;" role="presentation">◎</span>
        <div style="font-size: var(--at-text-small); line-height: 1.55; color: var(--at-muted);">
            Je schoten leg je vast op het
            <span style="color: var(--at-text); font-weight: 600;">schotenbord</span>, dat direct opent zodra je deze sessie opslaat.
            Daar tik je elk schot op de roos. Score en ring worden automatisch berekend.
        </div>
    </div>

    <div>
        <div class="at-label">OPTIES SCHOTENBORD</div>
        @php
            // Echte, persisterende user-voorkeuren (CreateSession::$boardPreferences).
            $optionRows = [
                ['key' => 'auto_ai_reflection', 'label' => 'AI-reflectie'],
                ['key' => 'decimal_notation', 'label' => 'Decimaal-notatie'],
                ['key' => 'board_show_rings', 'label' => 'Toon ringen-view'],
            ];
        @endphp
        <div style="margin-top: 10px; display: flex; flex-direction: column; gap: 8px;">
            @foreach ($optionRows as $option)
                @php $on = (bool) ($this->boardPreferences[$option['key']] ?? false); @endphp
                <button
                    type="button"
                    wire:click="togglePreference('{{ $option['key'] }}')"
                    role="switch"
                    aria-checked="{{ $on ? 'true' : 'false' }}"
                    aria-label="{{ $option['label'] }}"
                    style="display: flex; align-items: center; gap: 10px; font-size: var(--at-text-body); color: var(--at-text); background: none; border: none; padding: 2px 0; cursor: pointer; text-align: left; width: 100%;"
                >
                    <span style="width: 30px; height: 18px; border-radius: 999px; background: {{ $on ? 'var(--at-accent)' : 'var(--at-line)' }}; position: relative; flex-shrink: 0; transition: background 0.15s ease;">
                        <span style="position: absolute; top: 2px; left: {{ $on ? '14px' : '2px' }}; width: 14px; height: 14px; border-radius: 50%; background: var(--at-cta-text); transition: left 0.15s ease;"></span>
                    </span>
                    <span>{{ $option['label'] }}</span>
                </button>
            @endforeach
        </div>
        <div style="margin-top: 8px; font-family: var(--at-font-mono); font-size: var(--at-text-micro); color: var(--at-muted); letter-spacing: 0.08em;">VOORKEUREN · GELDEN VOOR AL JE SESSIES</div>
    </div>
</div>
