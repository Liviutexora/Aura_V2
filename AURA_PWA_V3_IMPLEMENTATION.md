# AURA V2 — implementarea PWA V3 Web Push

**28 noiembrie 2026 · Implementare LOCAL · Validare Windows raportată de proprietar; corecție de navigare inclusă**

## 1. Rezultatul implementării și documentele consultate

Web Push este integrat ca transport suplimentar al inboxului V2. Sunt implementate înscrierea și confirmarea dispozitivelor, preferințele, alegerea canalului în campanii, livrările persistente, retry, jurnalul real, extensia workerului V1 și App Badging progresiv. Eșecul Push nu anulează notificarea internă.

Contextul de lucru a inclus `AGENTS.md`, `AURA_PWA_AUDIT_V1.md` (§7.4, §8, §10, §11, §13.3), `AURA_PWA_V1_IMPLEMENTATION_AUDIT.md`, `AURA_PWA_OPERATIONS.md`, `AURA_PWA_V2_IMPLEMENTATION.md`, documentele UX/proiecte deja consultate la V2 și regulile relevante din skill-urile Laravel, testare și frontend. `.ai/rules` nu există în copia locală. Au fost reverificate codul V1/V2, versiunile Composer, rutele și schema efectivă.

Definițiile arhitecturale rămân în `AURA_PWA_AUDIT_V1.md`: §8 pentru arhitectură, §10 pentru V2 și §11 pentru V3. V2 a fost păstrată ca sursă unică de adevăr. Raportul independent V1 și documentul V2 sunt istorice și nu au fost suprascrise.

Diferență de mediu: cerința V3 menționează PHP 8.6; `AGENTS.md` și runtime-ul efectiv sunt PHP **8.4.27**. Codul și biblioteca au fost executate pe 8.4.27. Constrângerile bibliotecii permit PHP >=8.2; aceasta nu este o certificare prin execuție pe PHP 8.6 sau pe DEV/LIVE.

Nu s-au accesat Hetzner, DEV sau LIVE. Nu s-au executat commit, push, deploy, fresh/reset, seedere de notificări sau trimiteri reale către servicii Push. `.env` nu a fost modificat; nicio cheie VAPID reală nu a fost generată pentru aplicație în această sesiune. Cheile temporare din teste au fost izolate și eliminate.

## 2. Fluxul și integrarea cu V2

```text
Eveniment AURA / campanie confirmată
    -> outbox V2 -> un singur inbox Laravel + state_version
    -> intenții push_deliveries pentru dispozitivele active, când există opt-in
    -> scheduler -> queue webpush -> transport standard -> serviciul browserului
    -> același /sw.js -> mesaj OS generic -> inbox / țintă reautorizată
```

`NotificationService::enqueue()` are parametrul suplimentar `bool $push = true`. Evenimentele automate V2 îl pot folosi, sub rezerva opt-in-ului și a preferințelor. Un modul poate cere exclusiv inbox prin `push: false`. Campaniile manuale au `push_requested=false` implicit; administratorul poate selecta explicit „Notificare internă + Web Push”. Alegerea canalului intră în amprenta de idempotency și invalidează preview-ul la editare.

Inboxul, contorul și `read_at` rămân în V2. `PushDeliveryService::recordFor()` creează numai rânduri DB, în tranzacția de materializare. Operația Push este într-un savepoint: dacă pregătirea eșuează, inboxul rămâne înregistrat, outboxul păstrează `fanout_failed`, iar scannerul reia pregătirea. Nu se face rețea în tranzacția comercială sau în cererea de înregistrare a dispozitivului.

UUID-ul notificării V2 este reutilizat. Unicitatea `(notification_id, push_subscription_id)` și snapshotul `binding_id` împiedică dublarea inboxului sau reutilizarea unei livrări pentru o asociere nouă. La reîncercarea după un crash de transport poate exista o nouă transmitere către serviciul Push; tagul OS stabil reduce afișările duplicate, fără promisiune exactly-once.

Outboxurile istorice fără `push_requested` nu sunt convertite în Push. Mesajele procesate când Push este oprit sau fără opt-in nu sunt trimise retroactiv la activare. Un inbox absent sau mai vechi decât TTL nu este recreat prin recuperare.

## 3. Schema și migrările

| Structură | Date și integritate |
| --- | --- |
| `push_subscriptions` | UUID, user, endpoint hash unic, endpoint/p256dh/auth criptate și hidden, encoding `aes128gcm`, key_id, binding UUID, amprente HMAC ale sesiunii și stării de securitate, status, digest/expirare challenge, expirare asociere, last_seen, activare/revocare, timestamps. Index user/status. |
| `push_deliveries` | Notificare V2 opțională, dispozitiv, binding snapshot, scop challenge/notificare, payload challenge criptat și hidden, stare, încercări, disponibilitate, TTL, lease/token, cod HTTP/diagnostic și momentul acceptării. Indexuri pentru scanner și unicitate notificare/dispozitiv. |
| `push_session_revocations` | Amprenta HMAC a sesiunii, user și expirare. Nu conține ID-ul brut, cookie-ul sau tokenul sesiunii. Împiedică înregistrările deja autorizate care ajung la DB după logout. |
| Preferințe V2 | `push_enabled=false` implicit. Categoriile existente `mission_updates` și `announcements` se aplică și la transport. |
| Campanii V2 | `push_requested=false` implicit. |
| Outbox V2 | `push_prepared_at`, `push_error_code` pentru pregătire și recuperare independentă de inbox. |

Migrări create și aplicate exclusiv pe MySQL LOCAL `127.0.0.1`, baza `aura_v2`:

- `2026_11_28_155812_create_web_push_infrastructure.php` — batch 7.
- `2026_11_28_162428_create_push_session_revocations_table.php` — batch 8.

Sunt incrementale; nu rescriu preferințe sau date comerciale existente. Factories sunt disponibile pentru testare. Nu există seedere care să creeze dispozitive reale sau notificări DEMO.

## 4. Dispozitive, confirmare și lifecycle de cont

Activarea începe exclusiv la click în Setări. Browserul solicită permisiunea și creează subscription-ul cu cheia publică VAPID. Serverul validează endpointul și cheia EC P-256 plus secretul auth, salvează dispozitivul `pending` și creează o livrare de confirmare.

Challenge-ul aleator este trimis criptat prin Push, cu notificare vizibilă generică. Service Worker-ul îl confirmă direct prin POST cu sesiunea curentă și CSRF, fără să depindă de pagina Setări sau de variabila `pending` din aceasta (§7.3). Tokenul are digest pe dispozitiv, expiră în cinci minute și este utilizabil o singură dată. Payloadul criptat de transport este șters după acceptare/finalizare; digestul este consumat la confirmare. În browser, challenge-ul rămâne exclusiv în memorie: nu intră în IndexedDB, cache, storage, URL-uri sau datele notificării OS.

Un endpoint al altui cont nu este transferat prin upsert, inclusiv dacă asocierea veche este revocată. Utilizatorul poate reseta explicit abonarea browserului și apoi crea una nouă. Dacă furnizorul reutilizează exact endpointul vechi, serverul continuă să refuze transferul; nu există override administrativ de reasociere.

Mai multe dispozitive proprii sunt permise, cu o limită inițială de zece asocieri active/pending valide. Reînregistrarea aceleiași asocieri active în aceeași sesiune este idempotentă. O asociere nouă, altă sesiune sau stare de securitate schimbată cere o nouă confirmare. Expirarea browserului este respectată și nu prelungește lease-ul existent fără confirmare.

Logoutul înregistrează revocarea sesiunii sub blocarea utilizatorului, înainte de invalidarea Laravel, apoi revocă dispozitivele și livrările acelei sesiuni. Înregistrarea și confirmarea verifică aceeași evidență sub același lock. Protecția funcționează și când Web Push este oprit și nu revocă celelalte sesiuni ale contului.

Workerul verifică înainte de trimitere statusul contului, emailul verificat, preferințele, binding-ul, expirarea, revocarea sesiunii și amprenta stării de securitate. Schimbarea parolei, emailului, verificării, rolului sau statusului invalidează asocierea fără modificarea fluxurilor comerciale/auth existente.

Politica inițială a lease-ului este de 30 de zile, limitată suplimentar de expirarea furnizorului. Expirarea obișnuită a sesiunii web nu oprește automat mesajele generice în acest interval; logoutul explicit, revocarea și schimbarea securității le opresc. Accesul la detalii cere întotdeauna autentificare curentă. Revocările de sesiune sunt păstrate 31 de zile și curățate după expirare de scanner.

## 5. Rute și interfețe

Toate rutele sunt în grupul USER existent `auth + active + verified`, cu CSRF pentru mutații și antetele private existente.

| Metodă și cale | Nume / funcție |
| --- | --- |
| GET `/push/public-key` | `aura.push.public-key` — numai cheia publică și key_id |
| GET `/settings/push/devices` | `aura.push.devices` — lista proprie, fără endpoint sau chei |
| POST `/push/subscriptions` | `aura.push.store` — înregistrare pending / actualizare validată |
| POST `/push/subscriptions/{subscription}/confirm` | `aura.push.confirm` — posesie, sesiune și cont |
| GET `/push/subscriptions/{subscription}/confirmation?binding_id={uuid}` | `aura.push.confirmation` — context și CSRF pentru asocierea/sesiunea curentă |
| DELETE `/push/subscriptions/{subscription}` | `aura.push.destroy` — revocare proprie |
| PATCH `/settings/push/preferences` | `aura.push.preferences` — permite/suspendă Push pentru cont |

Limitatoare: activare 3/minut per cont/IP, confirmare/revocare/preferințe 20/minut, citire după limita V2 de stare. UUID-urile străine produc 404. User/status/security/binding nu sunt acceptate autoritativ din client.

Setările afișează suportul, permisiunea, starea reală, instrucțiuni iOS, confirmarea în curs/expirată, dezactivarea locală, dispozitivele proprii și suspendarea transportului pentru cont. Cardul de instalare PWA rămâne integral. Activarea pe un dispozitiv permite Push pentru cont; categoriile V2 continuă să se aplice.

SUPER ADMIN păstrează selecția de destinatari, snapshotul, preview-ul și confirmarea V2. Jurnalul diferențiază inboxul, citirea, dispozitivele eligibile la pregătire, așteptarea, acceptarea de serviciu, eșecul, omisiunea și invalidarea. Sunt afișate ultimele 30 de livrări, cu referințe/coduri, fără endpointuri sau secrete. Acceptarea nu înseamnă afișare sau citire. Anunțurile și Șabloanele independente rămân DEMO.

## 6. Procesare și semantica rezultatelor

Înregistrarea dispozitivului programează imediat după commit challenge-ul pe `webpush-confirmations`, conexiunea asincronă `database`. Schedulerul păstrează `webpush:process` la minut, cu `withoutOverlapping(10)`. Scannerul recuperează fanoutul, expiră dispozitivele/challenge-urile, reia lease-urile abandonate și pune maximum 50 de livrări în cozi, preferând challenge-urile, apoi notificările obișnuite din `webpush`. Cererea HTTP USER nu efectuează transport Push, inclusiv dacă driverul queue global ar fi `sync`.

`SendWebPushDelivery` serializează numai ID-ul livrării. `ShouldBeUnique` reduce dublurile din queue; protecția de consistență este lease-ul DB. În tranzacție se revendică livrarea și se verifică eligibilitatea, apoi tranzacția este închisă înainte de rețea. Eligibilitatea este verificată din nou înainte de transport. Rezultatul se salvează numai dacă lease-ul aparține aceleiași încercări.

| Rezultat | Comportament |
| --- | --- |
| 2xx | `accepted` — acceptată de serviciul Push |
| 404/410 | `expired` — dispozitiv invalidat numai dacă binding-ul coincide încă |
| 429 | retry cu respectarea `Retry-After`, backoff/jitter și TTL |
| 5xx / eroare temporară de transport | retry limitat |
| 3xx | eșec; redirectul nu este urmat |
| 400/401/403 și alte erori permanente | eșec distinct, fără invalidarea în masă a dispozitivelor sănătoase |
| Endpoint respins / configurație VAPID absentă | eșec fără cerere către un host nepermis |
| Preferințe schimbate, inbox citit, lease/binding/sesiune expirate | omisă; inboxul rămâne intact |

Valorile inițiale sunt în `config/webpush.php`: TTL notificare 3.600 secunde, challenge 300 secunde, maximum cinci încercări HTTP, timeout HTTP 10 secunde, lease 60 secunde și job timeout 45 secunde. Acestea sunt limite configurabile de pornire, nu garanții de latență. Notificările deja citite sunt omise implicit.

## 7. Securitatea transportului și Service Worker

`PushEndpointGuard` validează la înscriere și la fiecare trimitere HTTPS, hostul, portul, autoritatea și adresele DNS. Allowlistul inițial include FCM, Mozilla și subdomeniile Push Apple/Microsoft. Userinfo, fragmentele, caracterele ambigue, IP-urile literale și porturile diferite de 443 sunt refuzate.

Rezolvarea A/AAAA urmează cel mult șase nume CNAME. Orice răspuns privat, local, link-local, rezervat, de documentație, multicast sau IPv4-mapped nepermis refuză destinația. Clientul cURL folosește `CURLOPT_RESOLVE` cu IP-ul public verificat, verificare TLS/SNI, protocol HTTPS, proxy oprit și redirecturi oprite. Astfel, o a doua rezolvare DNS nu poate redirecționa cererea către rețeaua internă. Transportul PSR-18 este injectat explicit; nu există SDK Firebase/OneSignal.

Excepțiile bibliotecii nu sunt propagate cu endpointuri, headers sau lanțuri `previous`. Rezultatele adaptorului sunt numai cod HTTP, retry și cod de diagnostic. Endpointul, auth și cheia de criptare sunt criptate în DB și hidden; cheia VAPID privată rămâne în configurarea serverului. Nu există endpoint public de test care trimite la URL arbitrar.

Workerul existent `/sw.js` primește `push`, `notificationclick`, `pushsubscriptionchange` și mesaje de binding/stare. Nu există worker paralel. Strategia `fetch`, allowlistul offline și resursele cache V1 rămân neschimbate. Inboxul și JSON-ul autentificat nu intră în cache.

Titlul OS este `AURA`, cu pictograma existentă și mesajul generic „Ai o notificare nouă în AURA.” Nu sunt copiate titlurile private, nume, sume, note, dovezi, OTP sau resetări. Clickul permite numai originea curentă și centrul/endpointul de deschidere V2 ori Setări. Ținta V2 este reautorizată și GET nu marchează citit. La click explicit, o fereastră USER existentă este navigată și focalizată; în lipsa ei se deschide aplicația. Fereastra returnată de `openWindow()` este verificată și navigată dacă browserul a reutilizat-o la alt URL. Actualizarea workerului păstrează separat fluxul V1, fără reload forțat.

IndexedDB conține numai binding-ul opac și versiunea monotonă a stării, în `aura-push-v1`. Nu conține cont, endpoint, token, challenge sau conținutul inboxului. Payloadurile vechi sau ale altui binding nu pot restaura count-ul sau ținta acelui cont. Un mesaj deja acceptat nu poate fi rechemat garantat; rămâne generic.

App Badging este prevăzut în auditul original și este implementat progresiv: stare V2 autoritativă în foreground, count/version verificat la Push și curățare la logout. API-urile absente/refuzate nu blochează aplicația. Android poate afișa numai un punct prin notificările sistemului; iOS și desktop au propriile condiții. Nu există silent Push destinat exclusiv menținerii badge-ului.

Workerii vechi nu sunt activați forțat. Pagina verifică versiunea/capabilitățile workerului activ înainte să ofere activarea Push; pentru o versiune veche cere acceptarea update-ului V1 și redeschiderea Setărilor. Retirement curăță și binding-ul/badge-ul/notificările locale AURA, apoi păstrează procedura V1 de unregister. Cache-urile altor aplicații rămân neatinse.

### 7.1. Corecție LOCAL: `transport_unavailable` și Guzzle 8.5.0

La activarea unui dispozitiv Chrome, challenge-ul rămânea neconfirmat, iar livrarea primea `transport_unavailable` fără cod HTTP. Cauza reprodusă a fost configurația din `PushHttpClientFactory`: Guzzle 8.5.0 refuză `CURLOPT_PROTOCOLS` și `CURLOPT_REDIR_PROTOCOLS` în opțiunea `curl`. Excepția apărea înaintea conexiunii și era convertită de transport în codul generic `transport_unavailable`.

Diagnoza LOCAL a confirmat rezolvarea DNS, conexiunea cURL/TLS către rădăcina FCM și verificarea certificatului (`ssl_verify_result=0`). Criptarea și semnarea VAPID cu cheile existente au trecut cu HTTP simulat. Problema OpenSSL consemnată la implementarea inițială nu a fost cauza acestei erori reproduse.

Corecția elimină cele două opțiuni cURL incompatibile și folosește opțiunea Guzzle `protocols => ['https']`. Rămân active verificarea TLS, `CURLOPT_RESOLVE` pentru IP-ul validat, protecția SSRF, proxy-ul dezactivat și redirecturile blocate. `.env`, cheile reale VAPID și dependențele nu au fost modificate.

Regresia este acoperită suplimentar în `WebPushTransportTest`: cererea HTTPS trece prin clientul de producție, `CurlHandler`, `CurlFactory` reale și configurarea unui handle nativ cURL. Un decorator exclusiv de test eliberează handle-ul și oprește execuția înainte de `curl_exec`, fără transfer de rețea. Alt caz verifică refuzul HTTP de fabrica reală înainte de transfer. Ambele teste au eșuat pe configurația veche și trec după corecție; `MockHandler` singur nu detectase incompatibilitatea.

După aplicarea codului, operatorul trebuie să repornească workerul `webpush` pentru încărcarea versiunii noi și să reia activarea din Setări dacă challenge-ul a expirat. Corecția nu repornește automat procese și nu retrimite challenge-uri expirate. Livrarea reală rămâne de verificat manual.

### 7.2. Corecție LOCAL: destinația la click pe notificarea Windows

Proprietarul a confirmat manual pe Windows, la originea LOCAL cu portul 8002: activarea și confirmarea dispozitivului, Web Push cu interfața AURA închisă, deschiderea aplicației la click, contorul clopoțelului și badge-ul din bara de activități. A raportat revenirea în Setări, ultima pagină utilizată, în locul destinației așteptate. Această validare este raportată de proprietar; agentul nu a executat un test fizic Windows/Android/iOS după corecția de navigare.

Codul vechi căuta numai o fereastră cu URL identic destinației; în rest apela `openWindow()` fără navigare sau verificarea clientului returnat. Nu exista apel `WindowClient.navigate()`. Testele inițiale simulau exclusiv lipsa ferestrelor și nu detectau reutilizarea unei ferestre la `/settings`. Reutilizarea unui context PWA de Chrome/Windows este descrisă și în [documentația openWindow](https://developer.mozilla.org/en-US/docs/Web/API/Clients/openWindow); navigarea explicită folosește [WindowClient.navigate](https://developer.mozilla.org/en-US/docs/Web/API/WindowClient/navigate).

Separat, verificarea în citire a datelor LOCAL a găsit `target_type=null` în campaniile și notificările existente. Așadar, în acele înregistrări nu era persistat un link `/dashboard`; textul este și placeholderul câmpului opțional. Nu s-a constatat pierderea unui link valid la salvare: regresiile pentru campanie și transport confirmă păstrarea lui. Nu au fost corectate retroactiv datele și nu s-a modificat formularul/designul.

Regulile implementate:

- Cu link configurat, Push păstrează numai UUID-ul și URL-ul opac `/notifications/{uuid}/open`. Serverul caută exclusiv inboxul contului autentificat și rezolvă ruta internă permisă; `/dashboard` nu este introdus direct în payload.
- Fără link, destinația este `/notifications`. Un mesaj șters/inexistent sau aparținând altui cont primește aceeași redirecționare generică spre centrul contului curent, fără divulgare. Refuzurile de autentificare/stare/verificare email rămân în middleware; mutațiile asupra mesajelor străine rămân refuzate.
- O resursă proiect/misiune dispărută sau inaccesibilă și un tip de destinație necunoscut revin la centru. Clickul nu marchează mesajul citit.
- Confirmarea dispozitivului păstrează `/settings`, inclusiv dacă Push ajunge înaintea răspunsului de binding. Datele OS păstrează binding-ul opac deja existent în payload; challenge-ul rămâne exclus din ele. Un binding diferit de contul curent revine la centru.
- Workerul alege o fereastră USER de aceeași origine, preferând URL-ul identic și apoi fereastra focalizată, execută `navigate()` și focalizează clientul rezultat. O fereastră închisă sau o navigare nereușită permite încercarea `openWindow()`. Ferestrele externe și ADMIN nu sunt selectate pentru reutilizare.
- Când `openWindow()` returnează un client la alt URL, workerul îl navighează explicit către destinația validată și îl focalizează. URL-urile externe, ADMIN, parametrii și căile ambigue rămân nepermise în datele notificării.

Regresii țintite: **17/17 teste Node** pentru worker și **65/65 teste PHP, 537 aserțiuni**, în `NotificationCenterTest`, `NotificationSecurityTest`, `NotificationEventIntegrationTest`, `NotificationCampaignTest`, `WebPushDeliveryTest`. Testele noi ale workerului au reprodus lipsa navigării pe codul anterior. PHP a folosit SQLite `:memory:` și transport simulat; nu au fost trimise notificări reale sau modificate datele aplicației. Nu s-au schimbat `.env`, VAPID, dependențe sau schema.

Reverificare manuală după acceptarea update-ului PWA existent: creează o notificare nouă cu `/dashboard` introdus și salvat explicit, testează clickul cu AURA în Setări, apoi cu toate ferestrele închise. Repetă fără link (centru), pentru confirmarea dispozitivului (Setări), cu resursă inaccesibilă și după schimbarea contului (centru/autentificare). Notificările OS deja afișate pot proveni din workerul vechi; pentru verificare folosește mesaje noi.

### 7.3. Confirmare independentă de Setări și activare prioritară — 30 noiembrie 2026

Diagnoza DEV furnizată de proprietar identifică pierderea lui `pending` la reload, abandonarea mesajului în `confirmChallenge()`, lipsa POST-ului și întârzierea inițială de 35–46 secunde introdusă de scheduler. Cele trei răspunsuri Android HTTP 201 indică acceptare de serviciu, nu recepție efectivă sau activare. Intervenția de față a fost executată exclusiv LOCAL, fără acces la Hetzner și fără certificarea Android.

**Confirmare din Service Worker:** după recepție, workerul face GET pe noul endpoint de context, apoi POST `/confirm` cu challenge și binding, antet `X-CSRF-TOKEN`, `credentials: same-origin`, `cache: no-store`, `redirect: error`. Serverul verifică sub lock proprietarul, contul/emailul, sesiunea, revocarea, amprenta de securitate, binding-ul, starea și expirarea. Răspunsul de context conține numai starea, binding-ul și CSRF-ul sesiunii existente; nu include challenge, endpoint sau chei și nu este cache-uit. Nu se introduce un token persistent nou și nu se dezactivează CSRF.

Challenge-ul și CSRF-ul rămân în memoria workerului. Datele OS și IndexedDB păstrează numai binding-ul/versiunea opace existente. După succes, workerul trimite `AURA_PUSH_CONFIRMATION` paginilor eligibile, fără proof. Pagina nouă nu mai primește și nu mai confirmă challenge-ul, astfel încât reîncărcarea sau închiderea Setărilor nu întrerupe confirmarea cu sesiune/binding valide.

**Concurență:** POST-ul duplicat rămâne 409 și nu reactivează preferințe. Workerul recitește contextul la 409/419, cu maximum două cicluri, pentru a gestiona o pagină veche care a câștigat cursa sau rotația CSRF. Acceptă `active` numai după reautorizarea serverului pentru același binding. Confirmarea nu consumă din nou proof-ul. Logoutul sau schimbarea contului între GET și POST opresc activarea. Protocolul nou trimite binding explicit; cererile vechi fără câmpul suplimentar păstrează verificarea digestului rotit, contului și sesiunii.

**Prioritate:** `DB::afterCommit` programează imediat jobul pe `webpush-confirmations`, cu `webpush.confirmation_connection=database`, chiar când driverul global este `sync`. Rollback-ul nu trimite jobul. O eroare la punerea în coadă păstrează livrarea pending și diagnosticul administrativ sanitizat `queue_unavailable`; scannerul o poate recupera. Se reutilizează ShouldBeUnique, lease, retry și TTL. Scannerul alege challenge-urile înaintea livrărilor obișnuite. Nu sunt necesare migrări sau infrastructură nouă.

Comanda workerului LOCAL/DEV/LIVE când ambele cozi folosesc infrastructura `database`:

```text
php artisan queue:work database --queue=webpush-confirmations,webpush --timeout=45 --tries=3 --sleep=1 --no-interaction
```

Un proces separat numai pentru `webpush-confirmations` izolează confirmarea și de un send obișnuit deja început. Schedulerul rămâne la minut pentru recuperare, nu pentru prima programare. Nu se garantează latența rețelei/OS; se elimină așteptarea artificială a următorului minut. Dacă livrările obișnuite folosesc altă conexiune, păstrează workerul acelei conexiuni și consumă separat confirmările din `database`.

**USER:** endpointul dispozitivelor expune binding-ul și expirarea încercării pending numai sesiunii curente valide. UI recuperează starea reală după reload și arată: „Notificări dezactivate”; „Se activează notificările...” cu progres discret; „Notificări activate” cu verde; „Activarea notificărilor nu a reușit.” cu „Încearcă din nou”. Codurile tehnice nu sunt afișate utilizatorului; diagnosticele de transport rămân în jurnalul administrativ. Permisiunea rămâne exclusiv la click.

Reconcilierea se face la încărcare, revenire/focalizare, după mesajul workerului și la fiecare **4 secunde** cât pagina este vizibilă și încercarea este pending. Polling-ul se oprește la succes, expirare, logout sau ascundere și recitește serverul la revenire. Nu se adaugă storage pentru încercare sau tokenuri.

**Actualizare ulterioară pe medii:** livrează împreună PHP/JS/CSS/`sw.js`, reîncarcă configurația și repornește procesele Push cu noua comandă prin mecanismul de supraveghere existent. Pagina cere capabilitatea workerului **versiunea 2** pentru activări noi; acceptă update-ul PWA existent și redeschide Setări dacă workerul vechi este încă activ. Nu se adaugă reload sau skipWaiting forțat. Fără modificări `.env`, VAPID, dependențe sau autentificare generală. Oprirea Push trebuie să vizeze ambele cozi.

**Regresii:** noul `WebPushConfirmationTest` acoperă CSRF real, confirmarea fără Setări, reload, sesiune diferită, expirare, rebind, schimbarea securității, logout între GET/POST, schimbarea contului, utilizare unică, dispatch după commit/rollback, eroare de coadă și recuperarea prioritară. Testele Node acoperă workerul fără ferestre, pagina reîncărcată, cursa cu pagina veche, CSRF rotit și refuzuri, plus polling, revenire, expirare, logout și mesaje generice în UI. `phpunit.xml` fixează și conexiunea DB a queue-ului la SQLite, deoarece confirmările sunt asincrone chiar cu default `sync`. Transportul extern este simulat.

Rezultatul final al acestei corecții: **130/130 teste PHP, 878 de aserțiuni**, în noul `WebPushConfirmationTest`, cele patru clase Web Push existente, cele patru clase de notificări V2 și `PwaInstallationTest`. Separat: **33/33 teste Node** — 24 pentru worker și 9 pentru Setări. Pint, sintaxa PHP/JS și `git diff --check` trec. Nu au fost trimise emailuri/Push reale, nu s-au rulat migrări și nu s-a modificat baza aplicației. `.env`, `composer.json` și `composer.lock` sunt păstrate identic prin verificare SHA-256; nu s-au regenerat cheile VAPID.

Fișierele acestei corecții sunt `app/Services/PushSubscriptionService.php`, `app/Http/Controllers/PushSubscriptionController.php`, `app/Jobs/SendWebPushDelivery.php`, `app/Console/Commands/ProcessPushDeliveriesCommand.php`, `config/webpush.php`, `routes/aura-demo.php`, `public/assets/aura/push.js`, `resources/pwa/sw.js`, `resources/views/components/aura/push-settings.blade.php`, `public/assets/aura/notifications.css`, `phpunit.xml`, `tests/Feature/WebPushConfirmationTest.php`, `tests/Unit/WebPushWorker.test.cjs`, `tests/Unit/WebPushSettings.test.cjs` și cele două documente PWA V3/operaționale. Nu s-au executat commit, push sau deploy.

Limitări: dacă workerul este terminat sau rețeaua cade înaintea confirmării, proof-ul nu este persistat în browser pentru retry ulterior. UI urmărește starea până la TTL și apoi oferă o nouă activare. Recepția Android rămâne de validat fizic; nici testele automate, nici HTTP 201 nu o certifică. Testul manual ulterior trebuie să includă reload imediat, închiderea Setărilor după înscriere, revenire, logout înaintea Push-ului și schimbarea contului. Nu s-au executat probe fizice sau de concurență MySQL.

### 7.4. Stabilizare Web Push Android — bază LOCAL `e9f312e`

**Constatări confirmate în cod:** `readBinding()` aștepta IndexedDB fără timeout; deschiderea blocată și tranzacția abandonată puteau ține promisiunea și coada serială deschise înainte de `showNotification()`. Confirmările și notificările fără binding verificat foloseau același `aura-generic`. Starea inboxului ajungea la badge, dar nu exista reconciliere cu notificările deja afișate de sistem. Acestea sunt defecte/căi de întârziere constatate LOCAL, nu dovada cauzei recepției intermitente pe telefonul Honor.

**IndexedDB:** fiecare acces are un buget total de **1.000 ms**, incluzând deschiderea și tranzacția. Sunt tratate `blocked`, erorile și `abort`; la timeout tranzacția este abandonată, iar conexiunile deschise târziu sunt închise fără scrieri întârziate. O citire eșuată poate fi reîncercată la un eveniment ulterior. Fără asociere verificabilă se afișează mesajul generic, cu destinația sigură `/notifications`, fără contor bazat pe payload. Nu este necesară o fereastră deschisă; `event.waitUntil()` și serializarea sunt păstrate. IndexedDB rămâne limitat la binding/versiune, iar challenge-ul rămâne exclusiv în memorie. Comportamentele de blocare și abandon sunt definite de [IndexedDB](https://www.w3.org/TR/IndexedDB/).

**Taguri:** confirmările folosesc `aura-confirmation-{binding}`. Notificările obișnuite, inclusiv fallbackul generic cu identificatori valizi, folosesc `aura-notification-{binding}-{notification_uuid}`. Același mesaj păstrează același tag, iar mesaje distincte nu se mai suprascriu. Dacă lipsesc identificatori valizi, tagul generic este unic pentru eveniment; fără identitate nu se poate garanta deduplicarea. Datele OS conțin numai identificatori opaci și destinația internă sigură, fără challenge, CSRF, nume, email, sume sau text privat. `source_binding_id` este un indiciu opac pentru reconciliere și nu acordă drept de navigare sau autorizare.

**Citire și sistem:** evenimentul existent `aura:notification-state`, emis după citire individuală, citire globală și refresh foreground, este transmis prin `AURA_PUSH_STATE` binding-ului curent. Workerul enumeră notificările propriei înregistrări prin `getNotifications()`, selectează numai taguri AURA cunoscute ale acelui binding și trimite UUID-urile în loturi de maximum 50 la noul **GET `/settings/push/reconcile`**. Operațiunea nu marchează nimic drept citit și nu introduce o excepție CSRF; PATCH-urile de citire păstrează protecțiile existente.

Endpointul are `auth`, `active`, verificarea emailului și limitarea existentă `notification-state`. Sub lock se verifică proprietarul, binding-ul, sesiunea curentă, revocarea, amprenta de securitate, starea activă și expirarea dispozitivului. Sunt returnate numai `binding_id`, `read_ids`, `state_version`, `unread_count`. UUID-urile altui cont și notificările necitite nu sunt confirmate. Workerul verifică binding-ul și apartenența ID-urilor la lot, apoi închide selectiv numai notificările confirmate ca citite. Confirmările dispozitivului, alte taguri, alte conturi și notificările sosite după „Marchează toate” rămân neatinse dacă nu sunt citite pe server. Badge-ul API este actualizat cu versiunea autoritativă; o versiune veche nu suprascrie una nouă.

Enumerarea notificărilor are timeout de 1.500 ms; fiecare cerere de reconciliere are timeout de 4.000 ms și `AbortController`. La eșec nu se închide nimic fără confirmare. Următorul refresh foreground poate relua reconcilierea; nu există polling permanent în fundal sau Push silențios artificial. Tagurile vechi `aura-{uuid}` cu binding și URL identificabile sunt compatibile. Vechile notificări `aura-generic` fără identitate nu pot fi închise selectiv în siguranță prin acest mecanism și pot necesita ștergere manuală o singură dată. API-urile de enumerare/închidere sunt descrise în [Notifications Standard](https://notifications.spec.whatwg.org/).

**Actualizare:** capabilitatea workerului este **versiunea 3**, cerută de pagina de activare. Sursa `/sw.js` schimbată declanșează mecanismul existent de actualizare PWA, fără `skipWaiting` sau reload forțat și fără modificarea `.env`/`PWA_CACHE_VERSION`. Actualizarea trebuie acceptată în aplicație înainte de retestare; livrarea serverului nu înlocuiește instantaneu workerul activ pe telefon.

**Rezultate LOCAL:** **98/98 teste PHP, 690 aserțiuni**, pe SQLite `:memory:`: noul `WebPushReconciliationTest`, `WebPushConfirmationTest`, `WebPushSecurityTest`, `NotificationCenterTest`, `NotificationSecurityTest`, `PwaInstallationTest`, plus trei cazuri de schimbare/revocare rol și invalidare sesiuni din `AdminRoleTest`. **55/55 teste Node** verifică IndexedDB indisponibil/blocat/abandonat, scrieri blocate, conexiuni târzii, Push fără ferestre, taguri/deduplicare, citire individuală/globală, compatibilitate cu taguri vechi, loturi peste 50, izolarea conturilor, timeout de rețea și regresiile navigării/confirmării/UI. Pint, sintaxa PHP/JS și `git diff --check` trec. Nu s-au trimis mesaje reale și nu s-a modificat baza aplicației.

Fișierele intervenției: `resources/pwa/sw.js`, `public/assets/aura/push.js`, `app/Http/Controllers/PushSubscriptionController.php`, `routes/aura-demo.php`, `tests/Feature/WebPushReconciliationTest.php`, `tests/Unit/WebPushWorker.test.cjs`, `tests/Unit/WebPushSettings.test.cjs` și cele două documente PWA actualizate. Autentificarea/rolurile, serviciul de confirmare/revocare, cozile prioritare, `.env`, VAPID și dependențele sunt păstrate.

**Limite:** HTTP **201** confirmă acceptarea mesajului de către serviciul Push, nu recepția în worker, afișarea vizibilă sau citirea. Aceste etape sunt distincte în [RFC 8030, §5–6](https://www.rfc-editor.org/rfc/rfc8030.html#section-5). Indicatorul Android aparține launcherului/sistemului; închiderea notificărilor citite și `clearAppBadge()` pot ajuta, fără promisiunea controlului direct al numărului. Nu s-a validat pe Honor, Windows sau alt dispozitiv real în această intervenție. Cauza fizică a intermitenței rămâne nedemonstrată; nu se cer configurări complexe ale telefonului pentru utilizarea normală. Procedura DEV și matricea de retestare sunt în `AURA_PWA_OPERATIONS.md`.

## 8. Dependențe, PHP și configurare VAPID

Dependența directă adăugată este `minishlink/web-push` **11.0.0**, fixată în Composer. Au fost instalate șapte dependențe tranzitive: `php-http/discovery` 1.20.0, `php-http/httplug` 2.4.1, `php-http/promise` 1.3.1, `spomky-labs/base64url` 2.0.4, `spomky-labs/pki-framework` 1.6.3, `symfony/polyfill-php83` 1.43.0 și `web-token/jwt-library` 4.2.8. Nu au fost actualizate pachete existente. Guzzle 8.5.0 era deja disponibil.

Cerințe: curl, mbstring, OpenSSL cu EC/P-256, JSON și TLS funcțional. BCMath/GMP ajută performanța; BCMath este prezent LOCAL. `composer check-platform-reqs --lock` trece pe PHP 8.4.27. Generarea EC și criptarea bibliotecii au fost probate în teste, cu HTTP simulat.

Pe acest Windows, OpenSSL era încărcat, dar nu avea o configurație funcțională implicită pentru generarea EC. Testele au folosit numai în proces:

```powershell
$env:OPENSSL_CONF = 'C:\Program Files\Git\usr\ssl\openssl.cnf'
```

Procesele CLI/worker/server care generează chei sau criptează trebuie să aibă o configurație OpenSSL validă. Calea de mai sus este un exemplu LOCAL verificat, nu o cale de copiat pe Linux/DEV/LIVE. Nu au fost modificate setările sistemului.

`.env.example` definește numai nume și valori goale: `WEBPUSH_ENABLED=false`, `WEBPUSH_VAPID_SUBJECT`, `WEBPUSH_VAPID_PUBLIC_KEY`, `WEBPUSH_VAPID_PRIVATE_KEY`, `WEBPUSH_VAPID_KEY_ID=primary`, `WEBPUSH_PREVIOUS_KEYS={}`. Nu afișa `config:show webpush` în loguri sau capturi: configurația completă conține cheia privată.

Generare inițială LOCAL, fără afișarea cheilor:

```powershell
$env:OPENSSL_CONF = 'C:\Program Files\Git\usr\ssl\openssl.cnf'
php artisan webpush:generate-keys --write-env --no-interaction
```

Comanda salvează perechea în `.env`, refuză suprascrierea unei perechi existente și nu activează trimiterea. Completează apoi, într-un editor/configurator securizat, subject-ul public `mailto:` sau HTTPS și un key_id stabil. Nu publica și nu transmite cheia privată. Păstrează APP_KEY și backupurile necesare decriptării subscription-urilor.

Rotație normală: generează explicit o pereche într-un fișier secret separat cu `--env-file=CALE_SECRETĂ_NOUĂ`; păstrează vechea pereche în `WEBPUSH_PREVIOUS_KEYS`, mapată după vechiul key_id, cu câmpurile `public_key` și `private_key`. Configurează perechea nouă și un key_id nou pentru activările viitoare. Păstrează cheia veche pentru dispozitivele existente până la reabonare/expirare. Comanda nu poate roti automat cheia implicită. La compromitere, revocarea dispozitivelor și eliminarea cheii compromise reprezintă o operațiune explicită de incident. Nu genera chei la fiecare deploy sau rollback.

## 9. LOCAL, DEV, LIVE și deploy ulterior

Starea inițială predată LOCAL: cele două migrări V3 aplicate, `WEBPUSH_ENABLED=false`, fără chei reale sau procese pornite de agent. Ulterior, proprietarul a generat cheile, configurarea LOCAL a fost activată la cererea sa și proprietarul a pornit schedulerul/workerul și a raportat validarea Windows din §7.2. Corecția de navigare nu modifică această configurare și nu repornește procese.

Pentru fiecare mediu separat:

1. Confirmă URL-ul canonic, DB, backupul și configurația PHP/OpenSSL/TLS. Folosește origine, DB, queue și VAPID proprii mediului; debug off în LIVE. Pe telefon, HTTP pe un IP LAN nu este echivalent cu excepția secure-context localhost.
2. Instalează dependențele din lock prin procedura proiectului; nu executa un update general. Aplică cele două migrări înaintea traficului care folosește noul cod. Nu folosi fresh/reset sau down migrations pe date active.
3. Configurează VAPID în secret store/.env fără expunere și păstrează `WEBPUSH_ENABLED=false` până când workerul V3 și operarea sunt pregătite.
4. Sunt necesare `INTERNAL_NOTIFICATIONS_ENABLED=true`, `PWA_ENABLED=true`, `PWA_WORKER_ENABLED=true`, `PWA_WORKER_RETIREMENT=false`. Configurează `WEBPUSH_ENABLED=true` când mediul este gata și reîncarcă configurația prin procedura existentă.
5. Asigură schedulerul la minut. V2 păstrează `notifications:process --sync`; V3 adaugă `webpush:process` pe driverul queue existent. Pentru operare normală folosește o conexiune asincronă precum `database`.
6. Rulează un worker dedicat, de exemplu `php artisan queue:work database --queue=webpush-confirmations,webpush --timeout=45 --tries=3 --sleep=1 --no-interaction`. `retry_after` existent este 90 secunde. În DEV/LIVE folosește supravegherea procesului; nu porni procese concurente necontrolate.
7. Monitorizează pending/failed, vechimea pregătirilor, erorile VAPID, 429 și dispozitivele expirate. Nu confunda accepted cu citit. Limitarea volumului și egress-ul Push trebuie verificate pe infrastructura mediului.

Acesta este un runbook pentru o intervenție ulterioară; nu s-a executat deploy și nu s-au accesat serverele.

## 10. Testare automată și manuală

Testele PHP au folosit explicit `APP_ENV=testing`, SQLite `:memory:`, URL DB gol, mail/cache/sesiuni `array`, queue `sync`. Resolverul DNS este simulat în testele transportului, iar Guzzle folosește MockHandler pentru proba reală de criptare. `Http::fake()` nu este presupus suficient pentru clientul intern al bibliotecii.

Setul V3 conține teste pentru posesie/replay/expirare, actualizare, dispozitive multiple, conflict între conturi, logout inclusiv fără dispozitive, flaguri, preferințe recitite, un singur inbox, retry și lease, rebind, 404/410, 400/401/403/3xx/5xx/429, SSRF IPv4/IPv6/DNS/CNAME, chei criptate, CSRF, rate limit, generare VAPID fără afișare/suprascriere și transport criptat fără rețea.

Rezultate inițiale: rularea integrată V3 + V2 + PWA V1 + UserHeader + LoginSecurity + PasswordSessionInvalidation a trecut **139/139 teste, 935 aserțiuni**. Setul V3 a trecut și separat: **59/59 teste, 230 aserțiuni**. Cele **7 teste Node** pentru worker trec: conținut generic, count vechi, logout, click extern, retirement, bypass de cache și confirmare ajunsă înaintea răspunsului HTTP. Nu sunt teste fizice de browser/OS sau de concurență MySQL.

Verificarea punctuală după corecția Guzzle (§7.1) a rulat exclusiv `WebPushTransportTest` și `WebPushSecurityTest`: **35/35 teste, 86 aserțiuni**, pe SQLite `:memory:`, cu transport extern simulat și fără trimiteri reale. Rezultatele integrate de mai sus aparțin verificării inițiale; suitele generale nu au fost rerulate pentru această corecție.

Comenzi de reproducere în PowerShell, fără folosirea DB aplicației:

```powershell
$env:OPENSSL_CONF = 'C:\Program Files\Git\usr\ssl\openssl.cnf'
$env:APP_ENV = 'testing'
$env:DB_CONNECTION = 'sqlite'
$env:DB_DATABASE = ':memory:'
$env:DB_URL = ''
$env:CACHE_STORE = 'array'
$env:SESSION_DRIVER = 'array'
$env:MAIL_MAILER = 'array'
$env:QUEUE_CONNECTION = 'sync'
php artisan test --compact tests/Feature/WebPushSubscriptionTest.php tests/Feature/WebPushDeliveryTest.php tests/Feature/WebPushTransportTest.php tests/Feature/WebPushSecurityTest.php
node --test tests/Unit/WebPushWorker.test.cjs
```

**Test manual după configurare**, într-un mediu de test și cu propriile dispozitive:

1. Configurează cheile/flagurile și o origine HTTPS accesibilă dispozitivului; pentru desktop poate fi localhost. Verifică `php artisan config:show webpush.enabled` și driverul queue, fără afișarea cheii private.
2. Pornește schedulerul existent sau, dacă nu rulează, `php artisan schedule:work --no-interaction`. În alt terminal cu aceeași configurație OpenSSL pornește workerul dedicat de mai sus. Nu duplica un scheduler deja activ.
3. Deschide Setări, acceptă update-ul PWA oferit dacă workerul activ este vechi și redeschide pagina. Pe iOS/iPadOS deschide instalarea Home Screen. Apasă „Activează notificările”, acordă permisiunea apoi poți reîncărca sau închide Setări după înscriere: workerul confirmă independent, cu sesiunea validă, iar pagina recuperează starea la revenire. Confirmarea expiră în cinci minute dacă operarea nu funcționează.
4. Pentru verificare controlată fără procese permanente poți rula câte un lot `php artisan webpush:process --sync --no-interaction`; comanda face transport real numai după activarea/configurarea mediului. Pentru mesajele inbox rulează înainte `php artisan notifications:process --sync --no-interaction` când este necesar.
5. În SUPER ADMIN creează o campanie către contul de test, alege „internă + Web Push”, pregătește preview-ul și confirmă. Așteaptă procesarea. Închide fereastra AURA și verifică notificarea generică; clickul trebuie să ajungă la pagina permisă după autentificare. Nu interpreta închiderea forțată a browserului/OS ca livrare garantată.
6. Repetă cu „internă” și confirmă că nu se creează Push. Citește mesajul pe alt dispozitiv; contorul se reconciliază, iar livrările încă pending sunt omise conform configurației.
7. Activează două dispozitive, revocă unul și verifică independența celuilalt. Testează refuzul permisiunii, dezactivarea globală, expirarea confirmării și revenirea online.
8. Testează A -> logout -> B pe același dispozitiv: B nu vede dispozitivele lui A, vechile livrări nu restabilesc count-ul/ținta lui A, iar o abonare rămasă în browser poate fi resetată explicit înainte de activarea B.
9. Inspectează Cache Storage/IndexedDB: cache numai V1 public; baza Push numai binding/versiune opace. Verifică update/retirement cu două taburi și un formular nesalvat.
10. Înregistrează OS/browser/versiune, permisiune, instalare, stare fereastră/rețea și rezultatul observat. Testarea reală Android/iOS/desktop rămâne proprietarului; nu este declarată executată prin aceste teste simulate.

## 11. Rollback, limite și extensii viitoare

Oprire V3: oprește/izolează procesele care consumă `webpush-confirmations` și `webpush`, setează `WEBPUSH_ENABLED=false`, reîncarcă configurația și procesele persistente vizate. Joburile verifică flagul înainte de revendicare și înainte de transport, dar un proces deja pornit trebuie să primească noua configurație. Nu folosi queue clear global. Păstrează tabelele și VAPID pentru diagnostic; inboxul V2 continuă să funcționeze.

Servește `/sw.js` compatibil cu noul flag pentru clienții care revin. Un mesaj deja acceptat poate apărea ulterior, generic; nu există recall garantat. Pentru retragerea întregii PWA folosește procedura V1 din `AURA_PWA_OPERATIONS.md`, inclusiv endpointul de retirement menținut pentru clienții vechi. Nu șterge schema sau cheile prin reflex la rollback.

Limitări: validarea Push reală Windows este raportată de proprietar (§7.2), fără probe fizice Android/iOS sau reverificarea Windows după ultima corecție de către agent; fără runtime PHP 8.6 disponibil; fără test concurent MySQL; fără UI de retry pentru eșecuri terminale sau revocare globală printr-un singur buton. Acceptarea transportului nu este un certificat de citire. Suspendarea globală Push este disponibilă. Dispozitivele se reautorizează după expirare/securitate schimbată; nu există transfer automat între conturi. Serviciile browserelor/OS și restricțiile de baterie/rețea rămân factori de livrare.

Composer a raportat cinci advisories în trei pachete Symfony deja instalate (`http-kernel`, `mailer`, `routing`); versiunile lor nu au fost schimbate de această instalare. Nu au fost făcute actualizări generale în afara scopului. Aceste constatări trebuie evaluate în procesul separat de mentenanță înaintea unei lansări LIVE.

V4/V5 nu sunt implementate. Extensiile pot folosi UUID-ul inboxului, payloadul versionat, politicile din motorul central și interfața `WebPushTransport`; acțiunile interactive viitoare trebuie autorizate separat pe server. V5 nu primește implicit acces la datele sau cheile de dispozitiv.

## 12. Inventarul schimbărilor V3

V2 era încă necomisă la începutul sesiunii; `git status` include ambele etape. Inventarul următor descrie numai delta V3.

Fișiere noi:

```text
app/Console/Commands/GenerateVapidKeysCommand.php
app/Console/Commands/ProcessPushDeliveriesCommand.php
app/Contracts/PushDnsResolver.php
app/Contracts/WebPushTransport.php
app/Http/Controllers/PushSubscriptionController.php
app/Http/Requests/RegisterPushSubscriptionRequest.php
app/Jobs/SendWebPushDelivery.php
app/Models/PushDelivery.php
app/Models/PushSubscription.php
app/Services/NativePushDnsResolver.php
app/Services/PushDeliveryService.php
app/Services/PushEndpointGuard.php
app/Services/PushHttpClientFactory.php
app/Services/PushSubscriptionService.php
app/Services/StandardWebPushTransport.php
config/webpush.php
database/factories/PushDeliveryFactory.php
database/factories/PushSubscriptionFactory.php
database/migrations/2026_11_28_155812_create_web_push_infrastructure.php
database/migrations/2026_11_28_162428_create_push_session_revocations_table.php
public/assets/aura/push.js
resources/views/components/aura/push-settings.blade.php
tests/Feature/WebPushDeliveryTest.php
tests/Feature/WebPushSecurityTest.php
tests/Feature/WebPushSubscriptionTest.php
tests/Feature/WebPushTransportTest.php
tests/Unit/WebPushWorker.test.cjs
AURA_PWA_V3_IMPLEMENTATION.md
```

Fișiere V1/V2/configurație modificate pentru integrare:

```text
.env.example
composer.json
composer.lock
app/Http/Controllers/AuthController.php
app/Http/Controllers/PwaController.php
app/Http/Controllers/Admin/NotificationCampaignController.php
app/Http/Requests/Admin/StoreNotificationCampaignRequest.php
app/Models/NotificationCampaign.php
app/Models/NotificationOutbox.php
app/Models/NotificationPreference.php
app/Providers/AppServiceProvider.php
app/Services/NotificationCampaignService.php
app/Services/NotificationService.php
app/Services/NotificationTarget.php
public/assets/aura/notifications.js
public/assets/aura/notifications.css
resources/pwa/sw.js
resources/views/admin/pages/delivery-log.blade.php
resources/views/admin/pages/notification-form.blade.php
resources/views/layouts/app.blade.php
resources/views/profile/settings.blade.php
routes/aura-demo.php
routes/console.php
tests/Feature/NotificationCampaignTest.php
tests/Feature/NotificationCenterTest.php
tests/Feature/NotificationEventIntegrationTest.php
tests/Feature/NotificationSecurityTest.php
AURA_PWA_OPERATIONS.md
```

Surse primare pentru protocol și compatibilitate: [Web Push PHP](https://github.com/web-push-libs/web-push-php), [Apple: Web Push](https://developer.apple.com/documentation/usernotifications/sending-web-push-notifications-in-web-apps-and-browsers), [WebKit: Home Screen Web Push](https://webkit.org/blog/13966/webkit-features-in-safari-16-4/), [Chrome: Badging](https://developer.chrome.com/docs/capabilities/web-apis/badging-api), [Chromium: endpoint Push](https://chromium.googlesource.com/chromium/src/+/refs/tags/148.0.7734.4/components/push_messaging/push_messaging_constants.cc), [Mozilla: Autopush](https://mozilla-services.github.io/autopush-rs/http.html), [Microsoft: validarea canalului WNS](https://learn.microsoft.com/en-us/windows/apps/develop/notifications/push-notifications/wns-overview).
