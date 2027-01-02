# AimTrack — Gebruikersdocumentatie

Welkom bij de gebruikersdocumentatie van AimTrack. Hier vind je korte handleidingen
om snel op weg te zijn met je schietsessies, wapens, trends en de AI-coach.

## Handleidingen

- [Snel aan de slag](quickstart.md) — je eerste sessie binnen een paar minuten.
- [Sessies](sessions.md) — sessies aanmaken, schoten loggen en statistieken bekijken.
- [Wapens](weapons.md) — wapens beheren en koppelen aan sessies.
- [AI-coach](ai-coach.md) — hoe de AI-reflectie je groepering en patronen duidt.
- [Exporteren](export.md) — je sessies exporteren naar CSV of PDF.

## Contact & support

Vragen, feedback of een bug gevonden? We horen het graag.

- **E-mail:** [support@aimtrack.nl](mailto:support@aimtrack.nl)
- **Contactformulier:** <https://aimtrack.nl/contact>
- **Issues & broncode:** <https://github.com/Marcvdc/AimTrack>

## Waar je gegevens staan

AimTrack is open-source onder de MIT-licentie en self-hosted: de app en de database
draaien op je eigen server, en je logboek blijft daar staan.

### De AI-coach

De AI-coach is de plek waar de meeste gegevens uit je logboek naar buiten gaan. Dat
gebeurt op drie manieren: als je een reflectie of een wapeninzicht aanvraagt, als je de chat
op de coachpagina gebruikt, en als je een roosfoto laat omzetten in schoten. Telkens gaan er gegevens naar Anthropic (standaard
`api.anthropic.com`; een beheerder kan dat adres wijzigen met `ANTHROPIC_BASE_URL` en
`ANTHROPIC_URL`): in de chat je vraag, bij een reflectie of wapeninzicht een opdracht die
AimTrack zelf opstelt, bij een roosfoto de foto met een vaste opdracht. De chat haalt zelf op wat hij nodig heeft, dus welke gegevens
meegaan hangt af van je vraag. Het kan gaan om:

- **Sessies**: datum, baan en locatie, je ruwe sessienotities, je handmatige
  reflectie, en scores en treffpunten van je schoten, als statistiek.
- **Per wapen in een sessie**: afstand, aantal patronen, munitiesoort, afwijking en
  je omschrijving van de groepering.
- **Wapens**: naam, type, kaliber, **serienummer**, **opslaglocatie**, of het wapen
  actief of uit gebruik is, en je vrije wapennotities.
- **Eerdere AI-uitkomsten**: eerdere AI-reflecties op je sessies en eerdere
  AI-inzichten per wapen.
- **Roosfoto**: de foto die je uploadt, verkleind en zonder de locatie en andere
  metadata, het aantal schoten dat je invult en het roostype van je sessie. Het
  origineel bewaart AimTrack bij de sessie, met de metadata er nog in.
- **Het chatgesprek**: je vragen en de eerdere berichten uit hetzelfde gesprek, en
  wat de coach over je heeft onthouden (herinneringen).

Wat niet in die lijst staat, zoals je account, je exports en de wapenvelden voor
korrel, vizier, trekkergewicht en grip, stuurt de AI-coach niet mee.

Die verwerking loopt op de Claude-key die is ingesteld: die van jou, of de gedeelde key
van je vereniging. Onder dat account wordt de vraag dus verwerkt.

Je kunt het uitzetten. Zonder API-key doet AimTrack geen enkele AI-call: de AI-coach
staat dan niet in het menu en de chat blijft dicht. Een beheerder zet de AI-functie uit
met `FEATURE_AIMTRACK_AI=false` en draait daarna altijd
`php artisan pennant:purge aimtrack-ai`. AimTrack onthoudt namelijk per gebruiker of de AI
aan stond, vanaf de eerste keer inloggen en ook als je de AI nooit hebt gebruikt. Zonder
dat commando geldt het uitzetten alleen voor nieuwe gebruikers.

### Wie er binnen AimTrack meekijkt

Je logboek hoort bij je eigen account. Ben je lid van een vereniging in AimTrack, dan zien
de coaches en beheerders daarvan je sessies in een lijst, met je naam, datum, baan en score.
Is het ook je actieve vereniging, dan kunnen ze een sessie openen en je handmatige reflectie
en de AI-reflectie lezen. Wijzigen kunnen ze niets. Je e-mailadres ziet alleen een beheerder
van de vereniging.

### Wat je browser bij derden ophaalt

Ook zonder AI-coach laadt je browser in de app één ding van een externe dienst: je
avatar, van `ui-avatars.com`. Die dienst ziet daardoor je IP-adres en je initialen. De
lettertypes levert AimTrack zelf.

### Wat een beheerder verder kan inrichten

Daarnaast kan de beheerder van je installatie routes aanzetten waarlangs gegevens naar
buiten gaan, onder meer:

- **Mail** via een SMTP-server (`MAIL_MAILER`), voor onder meer het contactformulier en
  meldingen. Storingsmeldingen van de AI-coach gaan standaard naar
  support@aimtrack.nl (`AI_ALERT_EMAIL`).
- **Foutrapportage** naar Sentry, zodra `SENTRY_LARAVEL_DSN` is gezet.
- **Backups**: AimTrack maakt de nachtelijke databasedump op je eigen server. Of en
  hoe die buiten de server wordt bewaard, regelt de beheerder zelf, buiten AimTrack
  (zie [BACKUPS.md](../BACKUPS.md)).

Of die aan staan, weet de beheerder van je installatie.
