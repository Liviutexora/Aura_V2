# AURA V2 — Autentificare unică și roluri V1

30 noiembrie 2026. Implementare exclusiv LOCAL, solicitată în documentul atașat de proprietar, inclusiv crearea acestui document la secțiunea 12.

## Arhitectură

Se reutilizează guardul Laravel `web`, providerul Eloquent `User`, sesiunile, coloana `users.role` (`varchar(30)`) și autentificarea existentă. Nu există un guard paralel, bibliotecă nouă de roluri sau dependențe suplimentare. Inițial, baza LOCAL conținea un SUPER ADMIN și trei USER; aceste conturi și roluri sunt păstrate.

Anterior, loginul filtra contul după formular: `/login` accepta USER și `/admin/login` accepta SUPER ADMIN. Acum formularul public acceptă toate cele trei roluri eligibile, verifică identitatea prin `LoginAttempts` și alege destinația din rolul real al contului. Rolul din cerere nu este utilizat și nu există selector de rol sau informație publică despre rolul unei adrese de email.

| Rol | Destinație după autentificare și verificarea emailului |
| --- | --- |
| `user` | `/dashboard` |
| `admin` | `/admin/workspace` |
| `super_admin` | `/admin`, apoi `/admin/dashboard` |

Se elimină `url.intended` după loginul reușit pentru a aplica destinația rolului și a evita redirecționarea spre o origine străină sau o zonă incompatibilă. Conturile neverificate continuă prin mecanismul existent de verificare email. După verificare, administratorii ajung la destinația rolului; onboardingul abonamentelor USER este păstrat.

`GET /admin/login` redirecționează către formularul unic. `POST /admin/login` rămâne alias al aceleiași autentificări, cu același prefix de limitare IP. Vizitatorii care întâlnesc redirecționarea existentă către loginul ADMIN ajung astfel la formularul unic.

## Matrice și middleware

| Funcționalitate | USER | ADMIN | SUPER ADMIN |
| --- | --- | --- | --- |
| Autentificare publică, pentru cont activ | DA | DA | DA |
| Panou ADMIN minimal | NU | DA | DA |
| Dashboard și module SUPER ADMIN existente | NU | NU | DA |
| Selectare, atribuire și revocare ADMIN | NU | NU | DA |
| Modificarea unui SUPER ADMIN prin această funcționalitate | NU | NU | NU |

- `EnsureSuperAdmin` rămâne frontiera server a tuturor modulelor administrative existente și a operațiunilor de rol.
- `EnsureAdministrator`, alias `administrator`, permite numai ADMIN/SUPER ADMIN activi pentru indexul administrativ și panoul minimal, împreună cu `auth`, `active`, `verified:aura.verify-email`.
- `EnsureCurrentUserSession` recitește contul și verifică versiunea sesiunii. Are prioritate înaintea middleware-ului Laravel `AuthenticatesSessions`, care păstrează verificarea parolei din sesiune pe datele actuale.
- `EnsureActiveUser` refuză și rolurile necunoscute. Răspunsurile private rămân fără cache prin mecanismul existent.

ADMIN poate folosi funcțiile personale USER existente, pe propriul cont, conform politicilor actuale, fără acces la modulele SUPER ADMIN. Panoul minimal reutilizează layoutul administrativ, afișează identitatea reală, rolul, lipsa responsabilităților delegate și logout. Nu încarcă meniurile sau scripturile demonstrative SUPER ADMIN. Ascunderea meniurilor nu reprezintă mecanismul de autorizare.

## Atribuire și revocare ADMIN

Butonul auriu **Adaugă admin** este funcțional, fără DEMO. SUPER ADMIN caută și selectează un USER activ și verificat, verifică identitatea și consecințele operațiunii, apoi confirmă prin checkbox și parola proprie. **Revocă ADMIN** din lista utilizatorilor aplică revenirea la USER, cu aceeași confirmare. Lista și profilul afișează rolul real.

Rute noi sub `super_admin`:

- `GET /admin/admin-roles` — căutare/selectare;
- `GET /admin/users/{user}/admin-role` — confirmare;
- `POST /admin/users/{user}/admin-role` — USER → ADMIN;
- `DELETE /admin/users/{user}/admin-role` — ADMIN → USER.

Metoda HTTP stabilește operațiunea, iar ținta este legată de rută. Câmpurile suplimentare pentru rol, `user_id` și `auth_version` sunt interzise. Actorul, ținta și rolul curent sunt reverificate cu blocarea rândurilor într-o tranzacție. Conturile SUPER ADMIN și contul actorului sunt excluse. O confirmare veche sau o operațiune duplicată nu suprascrie un rol schimbat între timp. Promovarea cere USER activ și verificat; revocarea poate elimina și rolul unui ADMIN suspendat/inactiv.

CSRF rămâne activ. Scrierile sunt limitate la cinci cereri/minut pentru actor–IP. Se păstrează limitarea loginului, contoarele distribuite, dovada prin email, blocarea contului, Timebox și actualizarea sigură a hashului.

Jurnalul Laravel existent primește `admin.role_changed`, după modelul `admin.password_reset`, cu ID-urile actorului/țintei, rolul anterior/nou și momentul. Nu se înregistrează parole, cookie-uri, endpointuri Push sau chei. Ecranul general DEMO de audit rămâne DEMO.

## Sesiuni, recuperare parolă și Web Push

La schimbarea rolului, operațiunea incrementează `users.auth_version`, rotește `remember_token`, șterge sesiunile țintei pentru driverul `database` și elimină resetările de parolă în așteptare. Pentru orice driver de sesiuni, verificarea versiunii refuză accesul sesiunilor vechi la cererea următoare. Revenirea USER → ADMIN → USER nu reactivează sesiunea inițială. Un cookie remember vechi nu restabilește accesul; unul emis după reautentificare poate restabili versiunea actuală.

Asocierile Push active/pending ale țintei sunt revocate prin `PushSubscriptionService::revoke()`. Challenge-urile sunt invalidate, iar livrările pending/processing sunt oprite și payloadurile eliminate prin mecanismul existent. Parola țintei rămâne neschimbată. Sesiunile și dispozitivele actorului sau ale altor conturi nu sunt revocate. Sesiunile existente înaintea migrării sunt tratate ca versiunea zero, păstrând accesul conturilor nemodificate.

Recuperarea publică a parolei acceptă cele trei roluri eligibile și păstrează răspunsul generic. Tokenul criptat existent rămâne legat de identitatea și rolul din DB, cu expirare și utilizare unică. Rutele de recuperare SUPER ADMIN și linkurile existente rămân compatibile. Rolul din browser nu decide contul sau autorizarea resetării.

Motorul V2, transportul Web Push, challenge-ul în memorie, polling-ul, Service Worker-ul și destinațiile de confirmare sunt păstrate. Notificările rămân în Preferințe, iar corecția headerului mobil este conservată.

## Migrare și compatibilitate

`2026_11_30_080432_add_auth_version_to_users_table.php` adaugă un `unsignedInteger('auth_version')->default(0)`, fără schimbarea rolurilor, parolelor, abonamentelor, proiectelor sau recomandărilor existente.

Înainte de execuție au fost verificate configurațiile efective: `app.env=local`, driver `mysql`, host `127.0.0.1`, baza `aura_v2`. S-au inspectat schema și rolurile existente. După `--pretend`, a fost aplicată exclusiv această migrare:

```text
php artisan migrate --database=mysql --path=database/migrations/2026_11_30_080432_add_auth_version_to_users_table.php --no-interaction
```

După migrare: același SUPER ADMIN și aceiași trei USER, cu `auth_version=0`. Nu s-a atribuit sau revocat vreun rol în baza aplicației. Operațiunile funcționale de test au rulat exclusiv pe SQLite `:memory:`. Nu s-au folosit `migrate:fresh` sau `migrate:reset` asupra bazei aplicației.

Codul utilizează Laravel 13.42.0 și PHP 8.4.27. Nu s-au schimbat dependențele. PHP 8.6 nu a fost executat LOCAL. Migrarea folosește Schema Builder, fără SQL exclusiv SQLite; DDL-ul a fost executat cu succes pe MySQL LOCAL. Concurența pe MySQL/MariaDB și runtime-ul serverelor nu sunt validate de testele SQLite.

În alte medii, migrarea trebuie aplicată împreună cu codul, înainte de folosirea operațiunilor de rol. Eliminarea coloanei prin rollback necesită o procedură de invalidare a sesiunilor. Nu s-au efectuat instalări sau conectări la DEV/LIVE.

## Rezultatele verificărilor

- Set țintit de regresie: **284/284 teste PHP, 1.994 aserțiuni**.
- Două cazuri suplimentare pentru cereri HTTP directe USER/ADMIN către toate cele **105 rute administrative sensibile**: **2/2, 218 aserțiuni**. Accesul este refuzat cu 403 sau 404 pentru resurse/rute inexistente. Separat, se verifică păstrarea middleware-ului `super_admin` pe fiecare rută sensibilă.
- Total cazuri PHP distincte din verificarea finală: **286 trecute, 2.212 aserțiuni**, pe SQLite `:memory:`.
- Service Worker și UI Push: **33/33 teste Node**.
- Pint țintit pentru PHP modificat, verificări de sintaxă și `git diff --check`: trecute.

Selecția PHP acoperă rolurile, loginul comun/legacy, verificarea emailului, resetarea parolei, înregistrarea, profilul, sesiunile, matricea de autorizare, resetarea administrativă a parolei, izolarea utilizatorilor, instalarea PWA, centrul/securitatea/campaniile V2, înscrierea/confirmarea/securitatea/livrarea/transportul Web Push și navigarea profilului. S-au utilizat mailer array, notificări simulate și date criptografice fictive. Nu s-au trimis emailuri sau Push reale.

Pentru generarea cheilor fictive de dispozitiv, `OPENSSL_CONF` a indicat numai în procesul CLI fișierul existent `extras/ssl/openssl.cnf` din distribuția PHP LOCAL. Nu s-au modificat `.env`, TLS sau cheile VAPID. Un diagnostic inițial al providerului PHPUnit a fost corectat prin structurarea corectă a dataseturilor. Rezultatele finale sunt ulterioare corecțiilor.

## Fișiere și limite

Implementarea modifică `User`, `LoginAttempts`, `AuthController`, `EmailVerificationController`, `EnsureActiveUser`, `bootstrap/app.php`, `AppServiceProvider`, `routes/admin.php`, `Admin/UserController`, loginul Blade, layoutul ADMIN și lista utilizatorilor. Adaugă `EnsureAdministrator`, `EnsureCurrentUserSession`, `AdminRoleService`, `AdminRoleController`, migrarea și trei view-uri ADMIN: `workspace`, `admin-role-select`, `admin-role-confirm`.

Testele extinse sunt `AdminRoleTest`, `Auth/LoginSecurityTest`, `Auth/AccountEmailTest`, `Security/AuthorizationAccessMatrixTest` și `WebPushSecurityTest`. Ultimul verifică instalarea în Setările contului și componenta Push în Preferințe, conform reorganizării UI precedente.

Modificările necomise existente sunt păstrate. Singurul fișier anterior modificat extins în această etapă este lista utilizatorilor ADMIN, pentru activarea solicitată a butonului și afișarea rolurilor. Fișierele Web Push/PWA, celelalte ajustări UI, `.env`, `composer.json` și `composer.lock` au fost comparate prin SHA-256 și păstrate identic.

Nu s-au implementat permisiuni granulare, delegări de module, conturi de serviciu, tokenuri API, automatizări AI sau creare SUPER ADMIN. Nu s-au efectuat audituri generale, commit, push sau deploy. Verificarea vizuală manuală și validarea fizică Android/PWA rămân de efectuat. Nu există blocaje cunoscute în setul țintit verificat.
