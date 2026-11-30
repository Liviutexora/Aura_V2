# AURA PWA V1 — retragerea Service Worker

Pentru activare normală, `PWA_ENABLED=true` afișează instalarea PWA, iar Service Worker este înregistrat numai când setezi separat `PWA_WORKER_ENABLED=true`. Ambele flaguri sunt implicit `false`.

Procedura se aplică separat fiecărei origini unde PWA a fost activată, inclusiv DEV și LIVE. Menține HTTPS și endpointul public `/sw.js` pe aceeași origine și la același URL.

1. Configurează împreună `PWA_ENABLED=false`, `PWA_WORKER_ENABLED=false` și `PWA_WORKER_RETIREMENT=true`. Reîncarcă configurația aplicației prin mecanismul obișnuit al mediului, astfel încât noile răspunsuri HTML și `/sw.js` să folosească valorile actualizate.
2. Verifică răspunsurile publice. Paginile USER trebuie să includă `pwa.js` pentru cooperarea la retragere, dar să nu ofere controlul de instalare. `/sw.js` trebuie să rămână disponibil ca JavaScript valid, cu `Cache-Control: no-cache, no-store`, și să servească varianta cu `RETIRE=true`.
3. La următoarea pagină încărcată online, clientul caută o înregistrare existentă și solicită `registration.update()` fără a crea una nouă. Workerul de retragere se activează, șterge numai cache-urile AURA ale mediului curent, inclusiv versiunea activă, oprește fallbackul offline și execută `unregister()`. Documentele deja deschise pot rămâne temporar controlate. Nu forța reîncărcarea unui formular nesalvat.
4. Confirmă pe un dispozitiv cu PWA instalată anterior că înregistrarea dispare, cache-urile `aura-pwa-{mediu}-*` dispar, alte cache-uri rămân, iar navigarea online funcționează. Verifică și un dispozitiv revenit după o perioadă offline.

Păstrează `PWA_WORKER_RETIREMENT=true` și `/sw.js` disponibil cât timp există posibilitatea ca un client vechi să revină online. Nu există un interval fix care să dovedească retragerea tuturor dispozitivelor. Oprește modul de retragere doar după confirmarea că toate instalările vizate au primit workerul de retragere sau în cadrul unei decizii explicite de reactivare care tratează clienții încă vechi. Oprirea prematură poate lăsa un worker vechi instalat.

## Web Push V3 — activare și operare

Web Push este un canal al inboxului V2. `WEBPUSH_ENABLED=false` rămâne valoarea implicită; activarea necesită și `INTERNAL_NOTIFICATIONS_ENABLED=true`, `PWA_ENABLED=true`, `PWA_WORKER_ENABLED=true`, `PWA_WORKER_RETIREMENT=false`. Configurează separat originea HTTPS, baza de date, queue și VAPID pentru LOCAL, DEV și LIVE. Pe mobil, HTTP pe un IP LAN nu este un context securizat.

1. Instalează dependențele din `composer.lock` și aplică migrările incrementale `2026_11_28_155812_create_web_push_infrastructure.php` și `2026_11_28_162428_create_push_session_revocations_table.php` înainte de activarea codului. Ambele sunt deja aplicate în baza LOCAL la predarea V3. Nu folosi fresh/reset.
2. Verifică PHP curl, mbstring și OpenSSL cu generare EC/P-256. Pe Windows LOCAL, testele au folosit `$env:OPENSSL_CONF='C:\Program Files\Git\usr\ssl\openssl.cnf'`. Configurează un fișier OpenSSL valid în mediul proceselor PHP/worker; calea LOCAL nu se copiază pe alte servere.
3. Generează o singură pereche cu `php artisan webpush:generate-keys --write-env --no-interaction`. Comanda scrie în `.env`, nu afișează cheile și refuză suprascrierea. Completează securizat `WEBPUSH_VAPID_SUBJECT` (`mailto:` sau HTTPS) și `WEBPUSH_VAPID_KEY_ID`. Nu include secrete în Git, capturi sau loguri și nu genera chei la deploy.
4. Folosește queue asincronă existentă, de exemplu `QUEUE_CONNECTION=database`. Pregătește schedulerul la minut și workerul dedicat de mai jos; activează apoi `WEBPUSH_ENABLED=true` și reîncarcă configurația/procesele vizate prin procedura mediului. Un worker vechi păstrează configurația veche până la repornire.

```text
php artisan schedule:work --no-interaction
php artisan queue:work database --queue=webpush-confirmations,webpush --timeout=45 --tries=3 --sleep=1 --no-interaction
```

Comenzile se execută în terminale/procese separate. Nu dubla un scheduler deja activ. În LOCAL, DEV și LIVE, workerul de mai sus verifică mai întâi coada `webpush-confirmations`, apoi `webpush`, pe conexiunea `database`. Confirmările folosesc explicit această conexiune asincronă, chiar dacă driverul global ar fi `sync`, astfel încât cererea HTTP de activare să nu facă transport extern. Schedulerul V2 rulează `notifications:process --sync`; V3 păstrează `webpush:process` la minut pentru recuperare/retry, cu loturi de 50 și prioritate pentru challenge-uri. `retry_after` trebuie să depășească timeoutul workerului; configurația curentă este 90 secunde.

Pentru a izola confirmările și de o livrare obișnuită deja în curs, folosește un proces dedicat `php artisan queue:work database --queue=webpush-confirmations --timeout=45 --tries=3 --sleep=1 --no-interaction`, alături de workerul obișnuit `webpush`. Dacă notificările obișnuite folosesc altă conexiune decât `database`, păstrează workerul acelei conexiuni și consumă separat confirmările din `database`. În DEV/LIVE configurează aceste procese în mecanismul de supraveghere existent; nu adăuga Redis sau alte servicii pentru această funcție.

Pentru test controlat, fără procese permanente, `php artisan webpush:process --sync --no-interaction` procesează un lot și poate face transport real după configurare. Pentru mesaje interne rulează înainte `php artisan notifications:process --sync --no-interaction` când este necesar.

În Preferințe, utilizatorul apasă explicit activarea. Jobul tehnic este pus în coada prioritară imediat după commit; nu așteaptă următorul minut al schedulerului. La recepție, Service Worker-ul obține contextul CSRF autentificat și trimite singur POST-ul de confirmare, fără dependență de pagina Setări. Pagina poate fi reîncărcată sau închisă dacă sesiunea și binding-ul rămân valide. Challenge-ul este utilizabil o singură dată și expiră în cinci minute; un POST duplicat rămâne refuzat, iar workerul reconciliază starea activă deja autorizată.

Interfața verifică starea reală la încărcare/revenire/focalizare și după mesajul workerului. Cât activarea este în curs și pagina este vizibilă, verifică la fiecare patru secunde; se oprește la activare, expirare, logout sau când pagina este ascunsă. Nu afișează coduri tehnice. Pe iOS/iPadOS se folosește instalarea de pe ecranul principal.

După instalarea versiunii noi, reîncarcă configurația serverului și repornește procesele Push prin procedura mediului, cu noua comandă. Servește împreună PHP/JS/CSS/`sw.js` actualizate. Pagina cere acum capabilitatea workerului versiunea 3 pentru o activare nouă; acceptă actualizarea PWA existentă și redeschide Preferințe dacă workerul vechi este încă activ. Nu se impun reload/skipWaiting suplimentare. Nu sunt necesare migrări, schimbări `.env`, rotație VAPID sau modificări de autentificare.

Testul manual ulterior trebuie să includă activare cu reload imediat, închiderea Setărilor după înscriere, logout înaintea Push-ului și revenirea în aplicație. HTTP 201 de la serviciul Push înseamnă acceptare, nu dovedește recepția pe Android sau confirmarea pe server. Recepția reală Android rămâne de validat pe dispozitiv; această intervenție a fost făcută exclusiv LOCAL și nu a accesat Hetzner.

În SUPER ADMIN, trimite prima campanie doar către propriul cont de test, cu canalul „Notificare internă + Web Push”. Jurnalul diferențiază pregătirea, așteptarea, acceptarea de serviciu și invalidarea; acceptarea nu dovedește afișarea sau citirea. Monitorizează pending/failed, erori VAPID, 429 și dispozitive expirate fără a înregistra endpointuri sau chei.

Rotația păstrează perechea veche în `WEBPUSH_PREVIOUS_KEYS` după key_id și configurează o pereche/key_id noi pentru activările viitoare. Procedura completă, matricea manuală pentru logout/schimbare cont, browser, badge și update se găsesc în [AURA_PWA_V3_IMPLEMENTATION.md](AURA_PWA_V3_IMPLEMENTATION.md), secțiunile 8–10. Livrarea reală pe dispozitive nu a fost executată în sesiunea de implementare.

## Stabilizare Android: actualizare DEV și retestare

Această intervenție pornește din `e9f312e` și a fost implementată/testată numai LOCAL. Nu s-au accesat sau modificat DEV/LIVE. Sunt remediate trei căi constatate în cod: așteptarea IndexedDB nelimitată, tagul generic comun confirmărilor și lipsa reconcilierii citirii cu notificările sistemului. Nu este demonstrată cauza recepției intermitente pe Honor.

Accesul IndexedDB are timeout total de 1.000 ms și tratează blocarea, eroarea și abandonul. La eșec se afișează o notificare generică sigură. Tagurile separă confirmările de mesaje și deduplică UUID-ul aceluiași mesaj. La actualizarea inboxului în foreground, workerul închide numai notificările pe care serverul le confirmă citite, pentru sesiunea, contul și binding-ul curent, prin `/settings/push/reconcile`. Enumerarea și rețeaua au timeouturi, iar loturile au maximum 50 UUID-uri. Nu există polling permanent în fundal și nu sunt trimise Push-uri silențioase pentru badge.

Procedură pentru operator, de executat ulterior prin fluxul DEV existent:

1. Livrează împreună controllerul, ruta nouă, `push.js` și sursa `sw.js`; reîmprospătează cache-ul rutelor și procesele persistente relevante conform procedurii mediului. Nu sunt necesare migrări, instalări de dependențe sau schimbări `.env`/VAPID pentru această corecție. Păstrează schedulerul și cozile `webpush-confirmations,webpush` existente, fără procese duplicate.
2. Deschide AURA pe telefon și acceptă actualizarea PWA oferită. Închide celelalte ferestre AURA care mențin workerul vechi și redeschide aplicația dacă este necesar. Confirmă că workerul activ anunță capabilitatea **3**. Nu este suficient ca serverul să conțină fișierele noi; workerul vechi poate rămâne activ până la acceptarea update-ului.
3. Folosește notificări de test noi și propriul cont de test. Notificările generice vechi fără UUID/binding verificabil nu pot fi reconciliate selectiv și se pot șterge manual o singură dată înaintea testelor. Nu șterge datele aplicației și nu regenera cheile pentru actualizarea normală.
4. Verifică activarea din Preferințe, inclusiv reload imediat și închiderea paginii. Testează două notificări diferite succesive și separat o confirmare de dispozitiv: mesajele trebuie să rămână distincte. Duplicarea aceleiași notificări trebuie să păstreze un singur tag.
5. Cu două notificări vizibile în bara Android, marchează una citită în AURA: numai aceasta trebuie să dispară. Cu „Marchează toate ca citite”, trebuie să dispară toate notificările citite ale contului/dispozitivului; o notificare nouă, necitită, sosită ulterior trebuie păstrată. Verifică inboxul, clopoțelul și badge-ul pe platformele compatibile.
6. Repetă cu aplicația în background, toate ferestrele închise, ecranul blocat, după restartul telefonului și pe conexiunile uzuale Wi-Fi/date mobile. Înregistrează separat ora acceptării HTTP 201 și afișarea observată; include modelul Honor, versiunea Android, browserul/versiunea și starea instalării PWA. Nu trata setările avansate de baterie drept pași obligatorii pentru utilizatori.
7. Verifică logout, schimbare cont și schimbarea rolului: asocierea veche nu trebuie să poată confirma/reconcilia pentru noul cont. Repetă navigarea din notificare și citirea pe Windows, apoi pe celelalte platforme PWA vizate. Păstrează documentele/logurile de test fără endpointuri, chei sau date private.

**Interpretarea rezultatului:** HTTP 201 reprezintă acceptarea de serviciul Push; nu demonstrează recepția în worker, afișarea OS ori citirea ([RFC 8030](https://www.rfc-editor.org/rfc/rfc8030.html#section-5)). Indicatorul numeric Android este gestionat de sistem/launcher și poate depinde de notificările vizibile. Aplicația folosește închiderea selectivă și API-ul Badge acolo unde există, fără a garanta numărul Android sau afișarea în orice condiții. Erorile de enumerare/rețea amână reconcilierea până la următorul refresh foreground; nu justifică ștergerea notificărilor neverificate.

Validare LOCAL: **98 teste PHP, 690 aserțiuni**, exclusiv SQLite `:memory:`, și **55 teste Node**, toate trecute. Nu au fost trimise emailuri/Push reale. Detaliile și fișierele sunt în §7.4 din `AURA_PWA_V3_IMPLEMENTATION.md`. Validarea fizică Honor/Android și reverificarea Windows rămân de executat; problema recepției intermitente nu este declarată rezolvată definitiv.

## Oprirea Web Push V3

Oprește sau izolează procesele care consumă `webpush-confirmations` și `webpush`, setează `WEBPUSH_ENABLED=false` și reîncarcă configurația și procesele persistente vizate. Servește în continuare `/sw.js` compatibil pentru clienții vechi. Nu folosi queue clear global; păstrează inboxul V2, schema și VAPID pentru diagnostic. Livrările pending expiră conform TTL; mesajele deja acceptate de serviciul Push pot apărea ulterior, cu text generic.

Pentru retragerea întregii PWA aplică procedura V1 de mai sus. Workerul de retirement V3 curăță și binding-ul opac Push, badge-ul și notificările locale AURA. Nu executa down migrations pe date active și nu șterge/roti automat cheile la rollback.
