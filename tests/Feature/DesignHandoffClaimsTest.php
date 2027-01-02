<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;

// #162: de design-handoff is een export uit Claude Design. De copy in de app is
// eruit overgenomen, dus komen de onware claims hier terug (bij een nieuwe export
// of een kopie naar een andere map), dan vallen ze hier op voordat ze opnieuw in
// het product belanden. De chat-transcripten blijven buiten schot: dat is een
// verslag van destijds, en de README in de root van de handoff ook: die is van
// ons, niet geexporteerd, en noemt de gecorrigeerde claims juist bij naam.

dataset('onware handoff-claims', [
    'WM-4' => ['/WM-?4/i'],
    'conformiteit' => ['/\b(wet-)?conform(e)?\b/i'],
    'klaar voor inlevering' => ['/klaar voor inlevering/i'],
    'verified' => ['/verified/i'],
    'data verlaat de server niet' => ['/verlaat de server/i'],
    'alles draait lokaal' => ['/alles draait lokaal/i'],
    'alleen de AI-coach' => ['/alleen de AI-coach stuurt/i'],
    'NL-cloud' => ['/NL-cloud/i'],
    'alleen een eigen key telt' => ['/zonder eigen Claude-key/i'],
    'synchroniseert nergens heen' => ['/synchroniseert nergens/i'],
    'keuringsbrief' => ['/keuringsbrief/i'],
]);

test('de handoff-bestanden bevatten de gecorrigeerde claim niet meer', function (string $pattern): void {
    $files = Finder::create()
        ->files()
        ->in(base_path('.ai/design-handoff'))
        ->exclude('chats')
        ->notPath('/^README\.md$/')
        ->name(['*.jsx', '*.html', '*.js', '*.md']);

    expect(iterator_count($files))->toBeGreaterThan(0);

    $hits = [];

    foreach ($files as $file) {
        foreach (preg_split('/\R/', $file->getContents()) as $number => $line) {
            if (preg_match($pattern, $line) === 1) {
                $hits[] = $file->getRelativePathname().':'.($number + 1);
            }
        }
    }

    expect($hits)->toBe([]);
})->with('onware handoff-claims');

// De export stond hier in drie kopieën, waardoor een correctie steeds maar een deel van
// de bestanden raakte. `project/` is de enige bron.
test('elk handoff-bestand staat er maar één keer', function (): void {
    $files = Finder::create()
        ->files()
        ->in(base_path('.ai/design-handoff'))
        ->name(['*.jsx', '*.html']);

    $kopieen = collect($files)
        ->groupBy(fn (SplFileInfo $file): string => $file->getFilename())
        ->filter(fn (Collection $groep): bool => $groep->count() > 1)
        ->map(fn (Collection $groep): array => $groep->map->getRelativePath()->all());

    expect(iterator_count($files))->toBeGreaterThan(0)
        ->and($kopieen->all())->toBe([]);
});
