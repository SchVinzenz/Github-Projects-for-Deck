# API-Referenz (App-intern)

Basis: `/index.php/apps/deckgithubsync`, Auth: Nextcloud-Session (+ CSRF).

## Mappings (Nutzer)

| Methode | Pfad | Beschreibung |
|---|---|---|
| GET | `/api/v1/mappings` | Eigene Mappings mit `conflictPolicy` und `history` (maximal zehn Läufe) listen |
| POST | `/api/v1/mapping-preview` | Vorschau für die Einrichtung mit denselben Parametern wie beim Anlegen. Speichert kein Mapping. Maximal fünf Vorschauen pro Nutzer in fünf Minuten. |
| POST | `/api/v1/mappings` | Anlegen (`deckBoardId`, `githubOwner`, `githubNumber`, `direction`, `fieldConfig`, `githubRepository?`) – löst Project-ID + Feld-IDs auf |
| PUT | `/api/v1/mappings/{id}` | Richtung, Feldconfig (optional `fieldConfig._conflict` mit `newest`, `deck` oder `github`), `dateFieldId`, `githubRepository` ändern |
| GET | `/api/v1/mappings/{id}/date-fields` | Verfügbare GitHub-Datumsfelder für das Mapping |
| DELETE | `/api/v1/mappings/{id}` | Löschen |
| PUT | `/api/v1/mappings/{id}/users` | Nutzer-Mapping setzen (`users: [{githubLogin, deckUid}]`) |

## Deck & GitHub-Konto (Nutzer)

| Methode | Pfad | Beschreibung |
|---|---|---|
| GET | `/api/v1/deck/boards` | Eigene Deck-Boards (`id`, `title`) für Dropdowns |
| GET | `/api/v1/github/projects` | Projects des verbundenen GitHub-Nutzers und seiner Organisationen (`id`, `owner`, `number`, `title`, `url`) |
| GET | `/api/v1/github/repositories` | Repositories mit Issue-Schreibrecht für die Auswahl pro Mapping |
| GET | `/api/v1/github/status` | `{connected, login?, invalid?, oauth}` |
| PUT | `/api/v1/github/token` | PAT prüfen + speichern |
| DELETE | `/api/v1/github/token` | Verbindung trennen |

## Sync (Nutzer)

| Methode | Pfad | Beschreibung |
|---|---|---|
| POST | `/api/v1/sync/{id}/preview` | Vorschau ohne Schreibzugriff auf Deck oder GitHub. Gibt `changes` mit `action`, `title` und optional `conflict` zurück. Maximal fünf Aufrufe je Nutzer in fünf Minuten. HTTP 409 bei belegtem Mapping, HTTP 429 bei Überschreitung des Limits oder GitHub-Wartezeit (mit `retryAt`). |
| POST | `/api/v1/sync/{id}` | Mapping sofort syncen, gibt Statistik (`deck_to_github`, `github_to_deck`, `errors`, `warnings`, `history`) zurück |
| GET | `/api/v1/sync/{id}/status` | `lastSync`, Richtung |

## Admin

| Methode | Pfad | Beschreibung |
|---|---|---|
| GET/PUT | `/api/v1/admin` | GitHub-App-Daten, OAuth-Client, Webhook-Secret, Intervall |

## OAuth & Webhook

| Methode | Pfad | Beschreibung |
|---|---|---|
| GET | `/oauth/start` | Redirect zu GitHub (Session + State) |
| GET | `/oauth/callback` | Code einlösen, Token speichern, zurück zu den Einstellungen |
| POST | `/webhook/github` | Öffentlich, HMAC-geprüft (`X-Hub-Signature-256`), Bot-Updates werden ignoriert |
