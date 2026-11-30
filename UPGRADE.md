# Nadogradnja FiskAI (tehničko testno izdanje)

Ne koristiti izdanje za stvarno fiskalno poslovanje. Prije nadogradnje
provjerite oznaku verzije, SHA256SUMS.txt i potpis instaliranog APK-a.
Ne uklanjajte postojeću aplikaciju radi zaobilaženja nepodudarnog potpisa.

## Android

1. U postojećoj aplikaciji izvezite šifriranu sigurnosnu kopiju radnog prostora.
   Čuvajte kopiju i lozinku odvojeno; ne pohranjujte certifikate u GitHub.
2. Provjerite dostupnost i čitljivost kopije u zasebnoj testnoj instalaciji iste
   varijante. Ne koristite obnovljeni radni prostor istodobno na više uređaja.
3. Nadogradite samo paket s istim applicationId i kompatibilnim potpisom.
   FiskAI i FiskAI DEMO imaju zasebne identitete i pohranu. Testni APK nije
   zamjena za produkcijski potpisani paket.
4. Nakon nadogradnje provjerite broj dokumenata, brojače, evidenciju primitaka,
   zalihe, ulazne račune i statuse outboxa. Ne šaljite ponovno dokument
   s nepoznatim ishodom kao novi račun.
5. Kod greške ne brišite bazu, ne vraćajte stariji APK preko novije baze i ne
   pokušavajte destruktivnu migraciju. Sačuvajte postojeću instalaciju i kopiju
   te provjerite mogućnost oporavka na izoliranom testnom uređaju.

Room v10 nije potpuna normalizacija svih poslovnih domena. Aktualnu shemu
i preostale migracijske uvjete potražite u docs/ROOM.md i docs/BACKUP.md.

## Web i server

1. Zabilježite verziju izvornog koda i konfiguracije te izradite konzistentnu
   kopiju MySQL/MariaDB baze i datoteka. Tajne čuvajte izvan javnog direktorija.
2. Provjerite restore na izoliranoj bazi prije nadogradnje produkcije.
3. Zaustavite upise tijekom nadogradnje, postavite odgovarajuće verzije
   direktorija web/ i server/ te zadržite web/public kao document root.
4. Pokrenite `php server/bin/migrate.php` s migracijskim korisnikom;
   ne mijenjajte već evidentirane migracije. Koristite ograničen runtime račun.
5. Provjerite aktualne i arhivske cjenike, CSV/XML poveznice i KPD pretragu
   prije ponovnog dopuštanja upisa.
6. Kod neuspjeha ne pokrećite improvizirani SQL rollback. MySQL/MariaDB DDL
   može implicitno potvrditi transakciju. Oporavak provodite iz verificirane
   kopije uz prethodno sačuvane zapise i koordinirani povrat verzije aplikacije.

Ove upute nisu dokaz uspješne nadogradnje svake povijesne verzije.
Fizička provjera migracije, oporavka i produkcijske fiskalizacije ostaje uvjet
za produkcijsku objavu.

## Room schema 11

Migracija 10 → 11 dodaje zasebnu šifriranu tablicu `legal_decision_ledger`. Postojeći poslovni redci ostaju netaknuti; legacy odluke ne dobivaju izmišljenu regulatornu povijest. Prije nadogradnje napravite šifriranu sigurnosnu kopiju. Povratak na stariji APK nakon migracije nije podržan.

## Web editor i preview versionCode 16

Nema novih SQL ili Room migracija. Strukturirani obrazac objavljuje cijelu novu verziju cjenika preko postojećeg transakcijskog postupka. Prije objave provjerite da je unesen cijeli popis; za više od deset stavki koristite JSON unos. Stare verzije ostaju u postojećoj arhivi.

## Workspace backup v6

Ako ulazni račun ima potvrđeni lokalni datum i razlog odbijanja, izvoz koristi format 6. Aplikacija čita formate 1–5, a stara aplikacija mora odbiti v6 kako ne bi izgubila dokaz. Ne spuštajte verziju aplikacije ili ručno mijenjajte format kopije. Nema promjene SQL/Room sheme. Datirano odbijanje nije moguće prepisati ili vratiti u obradu bez budućeg korektivnog postupka. Nije potvrda eIzvještavanja.

## SQL migracija 017

Prije pokretanja migracije izradite šifriranu kopiju i provjerite obnovu. Migracija dodaje četiri radne računovodstvene tablice; ne mijenja postojeće tablice. Server backup uključuje nove tablice, a prethodne arhive 013–016 ostaju podržane. Obnovljena radna računovodstvena evidencija ostaje blokirana za upise; nema automatskog uklanjanja recovery holda. Ne vraćajte stariju serversku verziju na novu shemu.

## CAMT.053 uvoz

Koristi postojeću šifriranu bankovnu evidenciju i ne mijenja Room shemu. Identitet koristi OIB, IBAN i AcctSvcrRef. Za CSV i CAMT koristite isti stabilni identifikator; različiti identifikatori za istu stavku nisu automatski prepoznati. Različiti sadržaj istog identiteta odbija cijeli uvoz. Ograničeni profil 001.08 nije potpuna ISO validacija ili potvrda pojedine banke; grupirane stavke, storna, neknjižene stavke i druge valute nisu podržane. Uvoz nije automatsko knjiženje ni fiskalizacija.

## DEMO POS

Ne mijenja SQL/Room shemu. Nova snimka sadrži opcionalni posStock popis, a događaji koriste determinističke identitete iz dokumenta i proizvoda. Izvoz i obnova provjeravaju povezane događaje. Ne koristiti stvarne podatke; nije potvrda naplate niti fiskalizacije.

## DEMO računovodstveni promet

Izračun koristi postojeće nepromjenjive šifrirane dokumente, bankovne i gotovinske primitke te potvrđene alokacije. Nema nove sheme, automatskog stvaranja službenih temeljnica, PDV prijava ni promjene iznosa pohranjenih dokumenata. Početno/završno stanje odnosi se samo na lokalne DEMO dokumente i njihove potvrđene alokacije.

## Web administracija — uloge

Postojeće postavke ostaju valjane kada `FISKAI_ADMIN_USERS_JSON` nije postavljen. Za višekorisnički pristup jednog poslovnog subjekta konfigurirajte JSON direktorij prema server/README.md, s jedinstvenim hashiranim lozinkama. Ne postavljajte praznu varijablu; to isključuje pristup. Nema SQL migracije ni promjene korisničkih poslovnih podataka. Tajne čuvajte izvan repozitorija i web root-a.
