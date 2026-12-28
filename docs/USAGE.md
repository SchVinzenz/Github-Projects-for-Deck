# Benutzung

## Läuft der Sync automatisch?

Ja. Nach dem Anlegen eines Mappings musst du nichts weiter tun:

- Der **Cron-Job** synchronisiert alle fälligen Mappings automatisch
  (Intervall in den Admin-Einstellungen, Minimum 300 s). Dafür muss der
  reguläre Nextcloud-Hintergrundjob per System-Cron laufen
  (`cron.php`, siehe Nextcloud-Doku) – der AJAX-Modus reicht für
  regelmäßige Syncs nicht aus.
- Deck-Änderungen und ein konfigurierter **GitHub-Webhook** (GitHub App,
  Events `projects_v2_item` und `issues`) stellen das betroffene Mapping
  nach einer kurzen Bündelung in die Job-Warteschlange. Mit einem laufenden
  Nextcloud-Worker erfolgt der Sync wenige Sekunden später; ohne Worker beim
  nächsten Cron-Lauf.
- Der Button **Jetzt syncen** und `php occ deckgithubsync:sync [mapping-id]`
  sind nur für manuelle Zwischen-Syncs da. Die Statistik zeigt pro Lauf
  `deck_to_github`, `github_to_deck`, `errors` und `warnings`.

Hinweis: Schlägt ein Sync mit Fehlern fehl, wird `lastSync` nicht
aktualisiert – das Mapping bleibt fällig und wird beim nächsten Lauf erneut
versucht. Bei GitHub-Rate-Limits gilt zusätzlich ein Cooldown
(`Erneuter Versuch ab …` in der UI), damit Cron und Webhook das Limit nicht
weiter belasten.

## Vorschau und Verlauf

Öffne in den persönlichen Einstellungen das gewünschte Mapping und klicke auf **Vorschau**.
Die App liest das gesamte Projekt und zeigt voraussichtliche Änderungen an Karten,
Issues, Entwürfen, Listen und Statusoptionen. Sie markiert Konflikte und Einträge,
die sie aufgrund gleicher Titel verknüpfen würde. Kommentare und einzelne
Feldänderungen sind nicht enthalten. Die Abfrage verbraucht GitHub-API-Kontingent.

Die Vorschau schreibt keine Änderungen an Board oder Projekt und pausiert keine
Hintergrundjobs. **Jetzt syncen** liest die aktuellen Daten erneut. Für einen
ersten Test eignen sich ein separates Board und ein Testprojekt.

Unter **Sync-Verlauf** stehen bis zu zehn Läufe je Mapping, der neueste zuerst.
Die App speichert Zeitpunkt und Anzahl der synchronisierten Einträge, Fehler und
Warnungen. Sie speichert hier keine Kartentexte oder Fehlermeldungen. Beim Löschen
des Mappings löscht sie auch dessen Verlauf.

## Muss ein Issue-Repository angegeben werden?

Nein, es ist **optional**:

- **Ohne Repository** entstehen reine Project-Drafts (Titel + Beschreibung).
  Ideal zum Ausprobieren oder für Boards ohne Repo-Bezug.
- **Mit Repository** (Format `owner/repo`) wandelt die App neue Karten
  direkt in Issues um; bereits verknüpfte Drafts werden beim nächsten Sync
  in Issues in diesem Repository umgewandelt (Status und Daten bleiben
  erhalten). Issues werden nie in ein anderes Repository verschoben.

## Richtung pro Board und pro Feld

- Pro Mapping: **Bidirektional**, **Deck → GitHub** oder **GitHub → Deck**.
- Zusätzlich pro Feld (`Titel`, `Beschreibung`, `Status`, `Labels`,
  `Assignees`, `Startdatum`, `Fälligkeit`, `Kommentare`): beidseitig, nur
  eine Richtung oder `aus`.
- Bei bidirektionalen Mappings gilt standardmäßig die neuere Änderung.
  Unter **Bei Änderungen auf beiden Seiten** kannst du Deck oder GitHub
  bevorzugen. Das gilt pro Mapping für verknüpfte Einträge, deren Inhalte
  sich auf beiden Seiten seit dem letzten gespeicherten Stand geändert haben.
  Pull Requests bleiben auf GitHub schreibgeschützt.

## Stacks und Status

- Deck-Listen entsprechen den Optionen des GitHub-**Status**-Felds
  (Abgleich per ID, nicht per Name).
- Fehlt eine Liste als Status-Option (oder umgekehrt), legt die App sie
  automatisch an – in GitHub bzw. in Deck.

## Assignees: Nutzer mappen

GitHub-Logins und Nextcloud-Benutzer heißen fast nie gleich. Unter
*Felder & Nutzer* pro Mapping Zeilen im Format
`GitHub-Login → Deck-Benutzer` pflegen. Ohne Eintrag werden Assignees in
diese Richtung übersprungen (kein Fehler).

## Kommentare

Werden duplikat-geschützt übertragen und mit `[Deck]`- bzw.
`[GitHub user]`-Präfix markiert, damit die Herkunft erkennbar bleibt und
keine Echos entstehen.

## Löschen und Archivieren

Absichtlich zurückhaltend: Gelöschte oder archivierte GitHub-Items wirken
nur dann auf Deck-Karten, wenn ein Webhook-Event (`deleted`, `archived`,
`restored`) ankommt. Reines Fehlen im Listing löst **nie** Löschungen aus.
Umgekehrt genauso dokumentiert verhalten – im Zweifel auf beiden Seiten
aufräumen.

Archivierte oder gelöschte Deck-Karten werden beim Sync übersprungen. Die
Zuordnung bleibt bestehen: Wird die Karte wiederhergestellt oder
entarchiviert, läuft der Abgleich weiter. Das Archivieren einer Deck-Karte
archiviert das GitHub-Item nicht.
