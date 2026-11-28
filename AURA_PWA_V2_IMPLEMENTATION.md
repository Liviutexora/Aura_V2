# AURA V2 — implementarea notificărilor interne PWA V2

**28 noiembrie 2026 · Implementare LOCAL · Laravel 13.42.0**

## 1. Rezultat și domeniu

Este implementat un motor comun de notificări interne, cu inbox Laravel persistent, outbox recuperabil, clopoțel în headerul USER comun, centru paginat, preferințe, campanii SUPER ADMIN și integrarea evenimentelor reale. Funcționează independent de instalarea PWA și de Service Worker.

Cele trei migrări noi au fost executate exclusiv pe MySQL LOCAL, `127.0.0.1`, baza `aura_v2`. Nu au fost modificate date comerciale sau migrări istorice. Nu am creat campanii de probă pe baza aplicației și nu am pornit schedulerul sau un worker LOCAL. Testele au folosit SQLite `:memory:`.

Nu sunt implementate Web Push, VAPID, subscriptions Push, cereri de permisiuni OS, notificări native sau badge OS. Manifestul, iconițele și Service Worker-ul V1 nu au fost modificate. Nu s-au schimbat dependențe, reguli comerciale, autentificare, autorizare sau emailurile de securitate. Fără acces Hetzner/DEV/LIVE, commit, push sau deploy.

## 2. Documentația consultată și etapele PWA

Au fost inventariate cele **79 de fișiere Markdown** existente în proiect, inclusiv fișierele ascunse, cu excluderea `vendor`, `node_modules` și `.git`. Copiile identice au fost identificate prin SHA-256: `AGENTS.md` și `CLAUDE.md` au același conținut; cele 35 de fișiere din `.claude/skills` corespund celor 35 din `.agents/skills`. Nu există `.ai/rules` în această copie.

Documentele aplicației consultate:

- `AGENTS.md` și `CLAUDE.md` — reguli de implementare, versiuni, Boost, migrare, testare și Pint.
- `README.md` — contextul Laravel al repository-ului.
- `AURA_PWA_AUDIT_V1.md` — arhitectură, securitate, etapizare și contractele V2/V3.
- `AURA_PWA_V1_IMPLEMENTATION_AUDIT.md` — constatări istorice și limitele probelor V1.
- `AURA_PWA_OPERATIONS.md` — activare și retragere a workerului existent.
- `AURA_UX_AUDIT_V1.md` — în special notificările, navigarea și diferența dintre date reale și DEMO.
- `PROPUNERE_BAZA_DE_DATE_PROIECTE_V2.md` — proiecte, misiuni, verificări, mementouri și jurnalul tranzacțional.
- `docs/AURA_V2_UX_REGISTER_SUBSCRIPTIONS_PLAN.md` — parcursul contului, abonamentele și limitele modificărilor comerciale.

Documentația din subdirectoare a inclus următoarele fișiere din `.agents/skills`, împreună cu copiile lor identice `.claude/skills`:

- `laravel-best-practices/SKILL.md`; `rules/advanced-queries.md`, `architecture.md`, `blade-views.md`, `caching.md`, `collections.md`, `config.md`, `db-performance.md`, `eloquent.md`, `error-handling.md`, `events-notifications.md`, `http-client.md`, `mail.md`, `migrations.md`, `queue-jobs.md`, `routing.md`, `scheduling.md`, `security.md`, `style.md`, `validation.md`.
- `testing-best-practices/SKILL.md`; `rules/assertions.md`, `endpoint-tests.md`, `finding-features.md`, `isolation.md`, `naming.md`, `performance.md`, `review.md`, `security.md`, `test-data.md`.
- `tailwindcss-development/SKILL.md`.
- `infer-conventions/SKILL.md` și `references/checklist.md`; consultarea documentară nu a declanșat un sweep sau înregistrarea de reguli.
- `deploying-to-cloud/SKILL.md` și `reference/checklists.md`; consultarea documentară nu a declanșat operațiuni Cloud.

Skill-urile aplicate implementării: Laravel best practices, testing best practices și Tailwind development. Interfața existentă folosește în principal CSS static; noile stiluri urmează aceeași convenție, fără migrarea frontendului la Tailwind sau Vite.

**Definițiile exacte ale etapelor:**

| Etapă | Document și secțiuni |
| --- | --- |
| V1 — instalare | `AURA_PWA_AUDIT_V1.md` §9, „Plan PWA V1 — aplicație instalabilă”; promptul §13.1 |
| V2 — notificări interne | `AURA_PWA_AUDIT_V1.md` §8.2–8.4, „Motorul intern V2”, „Date noi propuse pentru V2”, „Campanii, preferințe și contor”; §10, „Plan PWA V2 — notificări interne și badge”; promptul §13.2 |
| V3 — Web Push | `AURA_PWA_AUDIT_V1.md` §8.5–8.6, „Transportul V3 și noile date”, „Abonare, dezabonare, chei și răspunsuri Push”; §11, „Plan PWA V3 — Web Push”; promptul §13.3 |

## 3. Diferențe între documente, cerința actuală și cod

- Auditul arhitectural descrie un moment anterior instalării V1. În codul actual există manifest, worker, instalare și header USER centralizat. Referințele sale la headere duplicate sunt istorice.
- Raportul independent V1 a constatat probleme de MIME, cache și retragere. Codul actual conține deja corecții punctuale: MIME de manifest, cache nominal, cleanup limitat pe mediu, worker de retragere și teste suplimentare. Această sesiune nu reprezintă o reevaluare vizuală sau o certificare completă a raportului V1.
- Auditul propunea inițial audiențe fără segmentare după abonament și fără notificări comerciale automate. Cerința actuală cere explicit aceste funcții; au fost adăugate prin citirea membership-ului efectiv și observarea jurnalului existent, fără editarea `MembershipService`, `SubscriptionAccess`, `ProjectEnrollment` sau `MissionProgress`.
- Badge-ul OS oportunist propus în audit este exclus explicit de cerința actuală. Nu există apeluri Badging API sau câmpuri OS fără utilizare.
- Preferințele urmează propunerea conservatoare din audit: actualizări de proiect/misiune active, anunțuri opționale inactive. Formularul admin oferă distinct informări de sistem și anunțuri opționale. Informările despre abonament rămân active.
- Pe lângă cele patru tabele propuse pentru V2 există `notification_clock`, cu un singur rând tehnic. Păstrează durabil pragul inițial al scanării temporale și împiedică tratarea expirărilor istorice ca evenimente noi.
- V2 este activ implicit numai în mediul `local`. În celelalte medii flagul este implicit oprit. Nu există retenție automată sau backfill.

## 4. Arhitectura și modelul de date

Fluxul comun este:

```text
Operațiune reală + jurnal existent, în tranzacția modulului
    -> observer -> notification_outbox pending
Commit
    -> scanner / job -> eligibilitate + preferințe
    -> Laravel database notification + outbox recorded + state_version, atomic
    -> inbox USER / contor / istoric SUPER ADMIN
```

`notifications` este singurul inbox. Este folosit modelul framework `Illuminate\Notifications\DatabaseNotification`, nu un model de inbox paralel. `UserInboxNotification::via()` folosește numai canalul `database`; notificarea nu implementează `ShouldQueue`. Înregistrarea în inbox se face în tranzacția exterioară controlată de `NotificationService`.

| Tabel | Conținut și integritate |
| --- | --- |
| `notifications` | Schema Laravel: UUID, tipul clasei, destinatar polimorf, `data`, `read_at`, timestamps. Index suplimentar pentru destinatar, necitite și data creării. |
| `notification_preferences` | Un rând per utilizator; `mission_updates=true`, `announcements=false`, `state_version=0`. FK către users, cu cascade. |
| `notification_campaigns` | UUID, creator, cheie de cerere unică per creator, amprenta cererii inițiale, titlu/corp/categorie, țintă, selector, stare, cursor, ID superior de utilizator, versiune preview, număr destinatari și momentul publicării. |
| `notification_outbox` | Destinatar, cheie/sursă/ID, campanie opțională, UUID de notificare rezervat, payload, stare, disponibilitate, înregistrare, încercări eșuate și cod de eroare. Unic `(source_key, user_id)` și unic `notification_id`; indexuri de procesare și campanie. |
| `notification_clock` | Rândul tehnic `id=1`; pragul se inițializează la prima scanare sau la verificarea primei expirări, sub blocare tranzacțională. |

Payloadul are `schema_version=1`, titlu, corp, categorie, țintă tip/ID, sursă, campanie și metadate. Titlul are maximum 160 de caractere, corpul 1.000. Conținutul este text, nu HTML executabil. Prioritatea nu este introdusă: nu există în această etapă o regulă reală de prioritizare care să o consume.

Outboxul are stările `pending`, `recorded`, `skipped`, `failed`. UUID-ul rezervat este păstrat și la retry. În tranzacția procesării se blochează campania când există, outboxul și apoi utilizatorul; crearea inboxului și marcarea `recorded` sunt atomice. Sursele proiectelor și abonamentelor rămân jurnalele comerciale existente.

Un eșec de materializare anulează tranzacția și programează retry cu backoff. După cinci eșecuri, intenția devine `failed`. Se păstrează codul generic `recording_failed`, fără textul brut al excepției sau payload personal în loguri noi. `skipped` poate indica opt-out, destinatar neeligibil, audiență schimbată, sursă temporală schimbată sau campanie anulată.

## 5. Interfața pentru alte module

Punctele comune sunt `NotificationService::enqueue()`, `process()`, `state()` și `markRead()`. Modulele folosesc `enqueue()`, cu o cheie stabilă derivată din operațiunea lor reală. Nu generează o cheie nouă la fiecare retry și nu apelează separat canalul `database`.

Exemplu de utilizare în tranzacția operațiunii:

```php
DB::transaction(function () use ($recipient, $operation, $notifications): void {
    // Operațiunea și jurnalul său sunt persistate aici.
    $notifications->enqueue($recipient, 'modul:'.$operation->id.':confirmat', [
        'title' => 'Operațiune confirmată',
        'body' => 'Ai o actualizare în contul tău AURA.',
        'category' => 'system',
        'internal_link' => '/dashboard',
        'metadata' => ['operation_id' => $operation->id],
    ], 'modul', $operation->id);
});
```

Metadatele sunt ale modulului apelant; nu trebuie să conțină parole, OTP, tokenuri de resetare, dovezi sau alte secrete. Nu se transmite din frontend un `user_id` autoritativ pentru operațiuni USER.

`NotificationTarget` convertește exclusiv căi USER aprobate la tip/ID. Sunt permise `/dashboard`, `/projects`, `/missions`, `/opportunities`, `/subscriptions`, `/settings`, `/projects/{id}` și `/missions/{id}`. Domeniile, query stringurile, fragmentele, auth, admin, schemele active și formele ambigue sunt refuzate. La deschidere se verifică din nou proprietarul proiectului sau misiunii.

## 6. USER: clopoțel, centru, preferințe și actualizare

- Headerul existent `components/aura/user-header.blade.php` include o singură componentă de clopoțel. Contorul inițial și cele mai recente cinci notificări sunt reale și randate pe server; la zero, contorul este ascuns.
- Panoul prezintă titlu, mesaj, dată, stare necitită, acces la țintă, citire individuală, citire integrală și link către centru. Are închidere, Escape, focus vizibil și adaptare la mobil.
- Centrul sortează descrescător după dată și ID, oferă filtre Toate/Necitite, 20 de rânduri per pagină, acțiuni individuale/integrale și stare goală.
- Preferințele sunt într-un formular separat în Setări. Schimbarea lor nu modifică profilul, rolul sau starea contului. Opt-in-ul ulterior nu readuce anunțurile deja omise.
- Când V2 este activ, `missionAlerts` și dialogul vechi nu se mai încarcă/afișează. Când flagul este oprit, comportamentul anterior rămâne disponibil.
- `notifications.js` face polling la 60 de secunde numai cât documentul este vizibil; reconciliază la revenire și la online, face backoff la erori și serializează cererile. Acțiunile de citire cerute în timpul unui refresh sunt puse în așteptare.
- Serverul returnează `unread_count`, `state_version`, o cheie opacă de context al contului/sesiunii și notificările recente. Răspunsurile cu versiune veche sunt ignorate; schimbarea contextului golește datele și reîncarcă documentul.
- `BroadcastChannel` transmite numai invalidare între taburi. La logout/pagehide sunt anulate actualizările în curs; datele inboxului nu sunt persistate în localStorage, IndexedDB sau Cache Storage.
- Lista centrului se actualizează printr-un fragment randat și escapat de Blade, fără reîncărcarea manuală a întregii pagini. În panoul client, textele sunt inserate cu `textContent`.

## 7. SUPER ADMIN: campanii și istoric

Modulul real înlocuiește numai paginile `notifications` și `delivery-log`. Folosește layoutul, navigarea, cardurile și tabelele administrative existente. Aceste ecrane folosesc ramura administrativă reală și nu încarcă motorul `admin.js` DEMO. Anunțurile și șabloanele independente rămân DEMO, etichetate astfel în navigarea modulului.

Audiențe: un utilizator, listă de maximum 100 de utilizatori selectați, utilizatorii cu un anumit plan **efectiv la momentul verificării**, sau toți utilizatorii eligibili. Campaniile manuale țintesc exclusiv rolul `user`, status activ și email verificat. Conturile SUPER ADMIN pot primi notificări automate despre propriile resurse în zona USER.

Destinatarii pot fi căutați după nume sau email exact, cu maximum 100 de rezultate. Căutarea se face înainte de completarea formularului; selecțiile deja salvate sunt păstrate în ciornă. Conținutul nu este salvat automat la căutare.

Flux: `draft -> preparing -> ready -> published`, cu `cancelled` și `failed` ca stări alternative. Preview-ul fixează un ID superior și materializează destinatarii în loturi de 100. Cursorul, numărul și intențiile se salvează împreună. Scannerul continuă pregătirile întrerupte. Limita inițială este de 10.000 de destinatari/campanie.

Până la confirmare, outboxurile campaniei au `available_at=null` și nu pot fi procesate. Ecranul de preview arată mesajul și numărul fixat. Confirmarea POST cere bifă explicită și versiunea preview curentă. Repetarea aceleiași confirmări nu retrimite. Refolosirea cheii de creare cu alt conținut produce 409. Editarea este permisă în draft/ready, invalidează snapshotul și cere un preview nou.

La înregistrare sunt reverificate contul, preferințele și apartenența la segmentul de abonament. Utilizatorii apăruți după snapshot nu sunt adăugați. Numărul fixat reprezintă audiența pregătită, nu promisiunea că fiecare destinatar va primi mesajul după eventuale schimbări. Anularea oprește intențiile pending și păstrează inboxurile deja create.

Istoricul arată creatorul, data confirmării, destinatarii fixați și numărul real de înregistrări, citite, necitite, omise și eșuate. Citite/necitite sunt calculate prin notificările existente; un inbox șters nu este numărat artificial ca necitit. `published` înseamnă trimitere confirmată; `recorded` înseamnă creat în inbox, nu afișat, citit sau livrat prin OS.

## 8. Notificările automate implementate

| Sursă reală | Notificare / deduplicare |
| --- | --- |
| `ProjectEvent: project_accepted` | Proiect acceptat; cheia evenimentului |
| `mission_assigned` | Misiune nouă; cheia evenimentului |
| `submission_reviewed` | Aprobare/respingere pentru misiune sau pas; cheia evenimentului; fără copierea dovezilor/notelor private în mesaj |
| `project_completed` | Proiect finalizat; cheia evenimentului; `mission_completed` nu produce un mesaj paralel |
| Prima finalizare Explorator | Condiția de progres pentru Mentor a fost îndeplinită; cheie unică per utilizator. Mesajul explică faptul că planul și oportunitățile continuă să condiționeze participarea. |
| `reminder_sent` | Mementoul din schedulerul existent; reutilizează cheia sa unică pe reminder/revizie |
| `SubscriptionEvent: activated/upgraded/plan_changed`, cu început efectiv | Abonament activat; cheie per membership/activare |
| Membership programat care devine efectiv | Detectare prin scanner, fără modificarea motorului de abonamente; aceeași cheie de activare |
| Membership efectiv, cu final în următoarele trei zile | Avertizare unică per perioadă; termenul este reverificat înainte de înregistrare |
| `SubscriptionEvent: expired` | Perioadă încheiată, după pragul motorului; cheia perioadei/expirării. Închiderea comercială rămâne responsabilitatea `memberships:expire`. |

Observerele scriu numai outbox, în tranzacțiile operațiunilor existente. Nu execută rețea, mail sau materializare în inbox în timpul operațiunii comerciale. O operațiune eșuată/rollback nu lasă intenția. Nu există scanare/backfill a jurnalului istoric. Expirările anterioare pragului sunt ignorate. Mesajele temporale care nu mai corespund perioadei sunt omise.

Modulele DEMO de comisioane, integrări sau alte module fără evenimente reale nu au fost transformate în producători funcționali.

## 9. Rute și securitate

Toate rutele USER sunt în grupul existent `auth + active + verified`. Toate cele administrative sunt în grupul existent `auth + active + super_admin + verified`. Nu există guard nou sau excepții CSRF.

| Metodă/cale | Nume rută / rol |
| --- | --- |
| GET `/notifications` | `aura.notifications` — listă HTML sau fragment JSON |
| GET `/notifications/count` | `aura.notifications.count` — stare autoritativă |
| PATCH `/notifications/read-all` | `aura.notifications.read-all` |
| PATCH `/notifications/{notification}/read` | `aura.notifications.read` — UUID, query numai prin titular |
| GET `/notifications/{notification}/open` | `aura.notifications.open` — reautorizare; nu modifică `read_at` |
| PATCH `/settings/notifications` | `aura.notifications.preferences` |
| GET/POST `/admin/notifications` | `aura.admin.notifications` / `.store` |
| GET `/admin/notifications/create` | `aura.admin.notifications.create` |
| GET/PATCH `/admin/notifications/{campaign}` | `aura.admin.notifications.show` / `.update` |
| POST `/admin/notifications/{campaign}/preview` | `aura.admin.notifications.preview` |
| POST `/admin/notifications/{campaign}/publish` | `aura.admin.notifications.publish` |
| POST `/admin/notifications/{campaign}/cancel` | `aura.admin.notifications.cancel` |
| GET `/admin/delivery-log` | `aura.admin.delivery-log` |

Măsuri: 404 pentru notificări sau ținte străine; validare Form Request; output Blade escapat; `textContent` pentru mesaje client; allowlist internă; mutații PATCH/POST cu CSRF; verificarea administratorului și în serviciul de campanii; chei unice și amprenta conținutului; blocări și snapshot versionat.

Limitatoare per cont/IP: stare 30/minut, citire/preferințe 30/minut, mutații campanii 10/minut. Filtrele și pagina sunt validate; câmpurile suplimentare nu intră în modelele sensibile.

Middleware-ul existent aplică `private, no-store, max-age=0`. Workerul V1 interceptează numai navigările din allowlistul său existent; `/notifications` și fetchurile JSON nu sunt incluse. Nu a fost nevoie de modificarea workerului.

## 10. Migrări și operare LOCAL / DEV / LIVE

Migrări create și executate LOCAL:

| Fișier | Batch LOCAL | Efect |
| --- | --- | --- |
| `2026_11_28_142027_create_notifications_table.php` | 5 | Inbox Laravel |
| `2026_11_28_142028_create_internal_notification_infrastructure.php` | 5 | Preferințe, campanii, outbox, prag tehnic și index |
| `2026_11_28_143939_set_optional_notification_announcements_default.php` | 6 | Defaultul anunțurilor opționale devine false; nu rescrie preferințele existente |

A treia migrare păstrează incremental corecția defaultului după ce primele două fuseseră deja executate LOCAL; nu s-a rescris o migrare aplicată și nu s-a folosit rollback/reset. Nu există seedere de destinatari sau notificări DEMO; factories sunt folosite numai în teste.

Configurația se află în `config/notifications.php`: flag `INTERNAL_NOTIFICATIONS_ENABLED`, queue `notifications`, lot 100, limită campanie 10.000, polling 60 secunde, avertizare la trei zile. `.env` nu a fost modificat.

Pentru DEV/LIVE, ulterior și separat de această sesiune:

1. Confirmă mediul, conexiunea DB și backupul; păstrează `INTERNAL_NOTIFICATIONS_ENABLED=false` cât timp schema nu este disponibilă.
2. Aplică incremental cele trei migrări prin procedura mediului; nu folosi fresh/reset sau seedere de notificări.
3. Setează explicit `INTERNAL_NOTIFICATIONS_ENABLED=true` și reîncarcă configurația prin procedura existentă.
4. Asigură schedulerul Laravel la minut, de exemplu cron pentru `php artisan schedule:run --no-interaction`. Intrarea nouă este `notifications:process --sync`, cu `withoutOverlapping(10)`; mementourile și expirările comerciale păstrează intrările lor existente.
5. Scannerul sincron procesează maximum 100 de intenții și câte un lot pentru maximum zece campanii în pregătire la fiecare rulare. Nu necesită worker dedicat. Pentru un lot manual LOCAL: `php artisan notifications:process --sync --no-interaction`.
6. Există și modul asincron: `php artisan notifications:process --no-interaction` pune ID-urile în queue. Dacă operatorul alege acest mod, consumă explicit queue-ul `notifications`, de exemplu `php artisan queue:work --queue=notifications --timeout=30 --tries=3 --sleep=1 --no-interaction`. Configurează scannerul în modul ales; nu dubla fără motiv ambele variante periodice. Driverul global nu se schimbă; `retry_after` existent este 90 secunde.
7. Verifică vechimea pending, numărul failed/skipped, pregătiri blocate și statisticile reale din jurnal. Volumul și debitul trebuie dimensionate înaintea campaniilor mari; limita inițială nu este o promisiune de latență.

Rollback funcțional: setează flagul false și reîncarcă configurația, inclusiv în procese persistente dacă există. Producătorii, scannerul, joburile și UI verifică flagul. Păstrează schema și datele; nu șterge outboxul, nu executa down migrations sau queue clear global. La reactivare, intențiile pending pot continua; cele omise/înregistrate nu sunt recreate.

## 11. Teste și rezultate

Configurația testelor a fost verificată și impusă în procese: `APP_ENV=testing`, `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`, URL DB gol, mail/cache/sesiuni `array`, queue `sync`. Nu exista config cache activ. Framework 13.42.0, PHPUnit 12.5.44 și Pint 1.32.3 au fost confirmate prin Composer.

**Cele 41 de teste V2 trec, cu 395 de aserțiuni**, în:

- `NotificationCenterTest`: inbox și UUID stabil, retry după purjare, contor/versionare, citire idempotentă, read-all, filtrare/paginare, header comun, preferințe, opt-in fără backfill, retry după eșec atomic și flag off.
- `NotificationCampaignTest`: individual/listă/toți, segment efectiv, verificarea eligibilității la procesare, snapshot, reluare loturi, invalidarea preview-ului, repetarea confirmării, confirmare obligatorie, anulare, istoric citite/necitite, limita de volum și cheia refolosită cu alt conținut.
- `NotificationEventIntegrationTest`: servicii reale de proiect și review, memento prin scheduler, activare/avertizare/expirare abonament, activare programată, sursă temporală schimbată, rollback, operațiune reală eșuată, lipsa backfillului și reautorizarea țintei.
- `NotificationSecurityTest`: guest, roluri/stări/verificare email, operațiuni admin, IDOR, URL-uri externe/sensibile/ambigue, validare conținut, XSS ca text, CSRF activ, rate limit, context de sesiune și compatibilitate V1.

Regresii relevante, executate cu V2 activ: `PwaInstallationTest`, `UserHeaderTest`, `ProjectWorkflowTest`, `SubscriptionInfrastructureTest`, `Auth/ProfileUpdateSecurityTest`, `Security/UserIsolationTest`: **58 de teste, 57 trecute și un eșec**.

Eșecul este `ProjectWorkflowTest::test_published_campaign_tracks_individual_deadlines_reviews_and_distinct_receipts`, linia 100. Testul activează trialul de 30 de zile, avansează timpul cu 30 de zile și cere apoi începerea proiectului; motorul existent refuză pentru că nu mai există abonament activ. Contraproba, rulată cu `INTERNAL_NOTIFICATIONS_ENABLED=false`, produce același eșec. Testul și regulile comerciale nu au fost modificate. Această limită împiedică declararea tuturor regresiilor ca trecute.

O rulare combinată anterioară ultimelor două cazuri V2 a avut 97 de teste: 96 trecute, același eșec, 909 aserțiuni. După adăugarea celor două cazuri s-a rerulat setul V2: 41/41 și 395 aserțiuni. Modificarea finală a statisticii necititelor a fost verificată prin rerularea `NotificationCampaignTest`: 8/8, 111 aserțiuni.

Au trecut verificările `php -l` pentru PHP nou/modificat, `node --check` pentru cele două scripturi noi, Pint `--dirty --format agent` și `git diff --check`. Rutele și noua intrare de scheduler au fost inspectate prin Artisan. Nu a fost necesar build Vite: asseturile noi sunt statice și încărcate explicit în layouturile existente.

## 12. Limitări și extensia V3

- Verificarea vizuală și funcțională finală pe desktop, mobil și PWA instalată rămâne proprietarului, conform cerinței. Nu sunt declarate probe fizice Android/iOS sau teste browser de polling, focus și schimb de cont.
- SQLite dovedește comportamentele funcționale și tranzacționale testate; nu certifică ordonarea blocărilor sub concurență reală MySQL. Schema a fost aplicată și inspectată LOCAL; nu s-a rulat un test concurent pe datele aplicației.
- Procesarea este în loturi; 10.000 de destinatari nu apar simultan în inbox. O campanie mare poate necesita mai multe rulări.
- Nu există retenție/purjare automată, retry administrativ al intențiilor terminale sau import istoric. Outboxul păstrează dovada idempotentă; nu trebuie șters ca metodă de retrimitere.
- Contorul este în interfața AURA. Nu există actualizare în fundal când aplicația nu rulează, badge OS sau notificări native.
- Sunt integrate numai evenimentele reale enumerate în §8; modulele DEMO și fluxurile fără infrastructură reală nu au primit automatizări fictive.

**Pregătirea arhitecturală pentru V3:** inboxul unic, sursele independente de transport, UUID-ul stabil, outboxul, preferințele, versiunea stării, țintele reautorizate și procesarea recuperabilă sunt disponibile. V3 poate crea evidențe de livrare Push în aceeași tranzacție cu inboxul, apoi expedia separat după commit. Transportul extern nu trebuie introdus în tranzacția V2.

V3 necesită în continuare aprobarea/verificarea bibliotecii de transport, VAPID separat pe medii, subscriptions pe dispozitive, dovadă de posesie, revocare și lifecycle de cont, SSRF/egress, retry/TTL și evenimentele workerului. Aceste funcții nu sunt implementate sau certificate prin V2.

## 13. Inventarul fișierelor

Fișiere existente modificate, strict pentru integrarea notificărilor:

```text
app/Providers/AppServiceProvider.php
resources/views/admin/layouts/app.blade.php
resources/views/admin/pages/delivery-log.blade.php
resources/views/admin/pages/notifications.blade.php
resources/views/components/aura/user-header.blade.php
resources/views/layouts/app.blade.php
resources/views/layouts/project.blade.php
resources/views/profile/settings.blade.php
routes/admin.php
routes/aura-demo.php
routes/console.php
```

Fișiere noi:

```text
app/Console/Commands/ProcessNotificationOutboxCommand.php
app/Http/Controllers/Admin/NotificationCampaignController.php
app/Http/Controllers/NotificationController.php
app/Http/Controllers/NotificationPreferenceController.php
app/Http/Requests/Admin/StoreNotificationCampaignRequest.php
app/Http/Requests/NotificationPreferenceRequest.php
app/Jobs/PrepareNotificationCampaign.php
app/Jobs/ProcessNotificationOutbox.php
app/Models/NotificationCampaign.php
app/Models/NotificationOutbox.php
app/Models/NotificationPreference.php
app/Notifications/UserInboxNotification.php
app/Observers/ProjectEventObserver.php
app/Observers/SubscriptionEventObserver.php
app/Services/MembershipNotificationScheduler.php
app/Services/NotificationCampaignService.php
app/Services/NotificationService.php
app/Services/NotificationTarget.php
config/notifications.php
database/factories/NotificationCampaignFactory.php
database/factories/NotificationOutboxFactory.php
database/factories/NotificationPreferenceFactory.php
database/migrations/2026_11_28_142027_create_notifications_table.php
database/migrations/2026_11_28_142028_create_internal_notification_infrastructure.php
database/migrations/2026_11_28_143939_set_optional_notification_announcements_default.php
public/assets/admin/notifications.js
public/assets/aura/notifications.css
public/assets/aura/notifications.js
resources/views/admin/pages/notification-form.blade.php
resources/views/components/aura/notification-bell.blade.php
resources/views/notifications/index.blade.php
resources/views/notifications/list.blade.php
tests/Feature/NotificationCampaignTest.php
tests/Feature/NotificationCenterTest.php
tests/Feature/NotificationEventIntegrationTest.php
tests/Feature/NotificationSecurityTest.php
AURA_PWA_V2_IMPLEMENTATION.md
```

Documentele istorice au fost păstrate. Acest fișier este singurul document nou al implementării.
