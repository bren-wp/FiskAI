# Promjene

## 0.1.1 — razvojni preview (versionCode 19)
- Radna bruto bilanca: početni saldo, promet i završni saldo po kontu, uključujući konta bez prometa u odabranom razdoblju. Jedinstveni InnoDB snapshot i provjera strukture povijesnih temeljnica; nije službeni porezni obrazac niti kriptografska potvrda integriteta.
- Regresije početnih stanja, izolacije subjekta i odbijanja temeljnice bez stavaka.
- Uklonjena konfiguracija automatiziranih Dependabot PR-ova; sigurnosni auditi ostaju uključeni.
- Usklađivanje oznake ranijih razvojnih preview izdanja s prerelease statusom.

## 0.1.1 — razvojni preview (versionCode 18)
- Poslovna web administracija jednog subjekta: odvojeni identiteti, četiri uloge, server-side provjere čitanja, pisanja i zaključavanja, kompatibilan prethodni administratorski račun. Direktorij korisnika konfigurira operator, ne postoji registracija ili multi-tenant CRUD.
- Automatski DEMO računovodstveni promet: potraživanja, prihod, izlazni PDV, gotovina i banka; potvrđene alokacije zatvaraju potraživanja, izračun početnog i završnog stanja po razdoblju. Jedna SQLite transakcija za provjeru izvora. Radna konta, ne službene porezne knjige.
- DEMO POS zaključenje: lokalna snimka, outbox i skladišni izlazi u jednoj SQLite transakciji; idempotentan identitet, rollback kod nedovoljnih zaliha i provjera povezanosti pri backupu/restoreu. Nije naplata ili fiskalizacija.
- Ograničeni retry Gradle dohvaćanja Compose plugina samo kod prepoznatog problema rezolucije; ostali padovi ostaju blokirajući.
- Ograničeni CAMT.053.001.08 XML uvoz knjiženih EUR stavaka, zajednička deduplikacija s CSV-om po bankovnoj referenci, odbijanje storna i grupiranih stavaka, ručna potvrda primitka.
- Regresijski testovi CAMT uvoza i konflikata identiteta.
- Radno web računovodstvo: ručni kontni plan, uravnotežene temeljnice, dnevnik knjiženja, promet konta, lokalno zaključavanje razdoblja i izolacija OIB-a.
- Nedestruktivna SQL migracija 017, uključivanje novih tablica u šifrirani server backup i blokada upisa nakon obnove.
- MySQL/MariaDB i Chromium E2E regresije; rezultati ovise o CI.
- Ovo nije službeni kontni plan, porezna knjiga ili produkcijsko povezivanje fiskalizacije.

## 0.1.1 — razvojni preview (versionCode 17)
- Lokalno evidentiranje stvarnog datuma i razloga odbijanja ulaznog eRačuna, prikaz nominalnog roka i razlikovanje starijih zapisa bez dokaza. Nema službenog slanja.
- Workspace backup v6 kada postoji dokaz odbijanja; stariji formati ostaju čitljivi, starije aplikacije ne smiju vratiti v6.
- Prijedlozi DEMO naplate prema točnom preostalom iznosu, upozorenje na višeznačnost, ručna potvrda.
- AI razgovor s najviše četiri prethodne razmjene, zaseban pristanak na slanje konteksta; privremena povijest bez automatskog slanja poslovne baze.
- Instrumentacijski testovi lokalnog odbijanja, obnove i AI zahtjeva; CI potvrda je obvezna.

## 0.1.1 — razvojni preview (versionCode 16)
- Strukturirani web editor cjenika robe i usluga; postojeća autorizacija, CSRF, verzioniranje i CSV/XML objava ostaju obvezni. Ograničenje obrasca je 10 stavki; veći popisi koriste postojeći JSON unos.
- Regresijski testovi strukturiranog unosa i Chromium E2E objave; status potvrđuje CI.
- Jedinstven preview tag vezan uz versionCode, provjera stvarne objave i metapodataka.
- Regulatorni nadzor: dodatna službena Cellar putanja za dokumente ViDA, uz provjeru identiteta i fail-closed obradu.

## 0.1.1 — prethodni razvojni preview
- Obvezan UPGRADE.md, nedestruktivne upute za Android i server, stroža kontrola sigurnosti ZIP zapisa i oba SHA-256 manifesta originalnog brendinga, regresijski testovi kontrole objave.
- Ispravljeno automatsko snimanje kataloga: usklađen naziv gumba, selektori normaliziraju razmake bez djelomičnih podudaranja, provjerava se otvaranje novog artikla, dodani regresijski testovi selektora i dijagnostika neuspjele snimke.
- Stroga provjera XML referenci i deklaracije prije DOM parsiranja; odbijanje nepoznatih entiteta, nedopuštenih Unicode referenci i processing instructions. Instrumentacijski testovi sada identificiraju pojedinačni neispravan ulaz; dodani JVM regresijski testovi.
- Ispravljen Android DOM parser koji ne podržava SAX external-general-entities; zajednički ograničeni UTF-8 parser za UBL i CIS Echo, zabrana DTD/vanjskih entiteta, testovi na emulatoru.
- Room v8: šifrirani bankovni izvodi i nepromjenjiva evidencija potvrđenih primitaka, CSV uvoz, deduplikacija, ručna klasifikacija, radni KPR pregled, backup/restore. Nije službeni porezni obrazac.
- Offline JIR verifier: službeni XSD, neovisni certifikat i SHA-256 pin, XMLDSig, korelacija ID-a poruke i negativni testovi. Bez stvarnog slanja.
- Room v7: individualni šifrirani ulazni računi, nedestruktivan cutover stare kolekcije, CAS promjena statusa, objedinjeni backup/restore i migracijski testovi.
- SHA-256 pinovi stvarno preuzetih službenih EDUC/PROD WSDL v1.10 arhiva i XSD-a; offline validacija potpisanog primjera prema stvarnom EDUC XSD-u u posebnom CI workflowu.
- Ulazni eRačuni: lokalni uvoz ograničenog podskupa UBL XML u EUR, provjera OIB primatelja, deduplikacija, šifrirani original, lokalna obrada, statusni pokazatelji i filtriranje prema referenci 07; uključeno u backup. Bez potvrde CIUS ili mrežne razmjene.
- Katalog proizvoda i usluga prema referenci 08: kategorije, pretraga, sortiranje, PDV filtar, kompaktni popis, izbornik stavke i jedinice mjere u katalogu, nacrtu i POS-u. Vizualna verifikacija još nije završena.
- Backup sadržaj v3 uključuje kanonske Room dokumente i outbox; transakcijski restore u objedinjenu bazu, SENDING → UNCERTAIN, test migracije i nastavka broja.
- Objedinjena fizička SQLite/Room baza v6, migracija DEMO dokumenata i prethodnog outboxa, Room autoritet numeriranja na aktivnom DEMO zaslonu.
- Offline XSD validator s provjerenim lokalnim SHA-256 manifestom i blokiranjem vanjskih ovisnosti; sintetički testovi, službeni ugovori još nisu uvezeni.
- Room DAO atomska lokalna alokacija broja, dokumenta i outboxa s migracijskim pragom, idempotencijom i testovima rollbacka. Aktivni cutover nije uključen.
- Prva Room integracija: lokalna priprema DEMO dokumenta i trajni outbox, transakcijski upis, jedinstveni identitet, CAS claim, UNCERTAIN oporavak i nepromjenjivost; bez mrežnog slanja.
- Nedestruktivna SQLite migracija v4→v5: zabrana INSERT OR REPLACE nad nepromjenjivim dnevnicima; broj i godina novog DEMO računa te novo stanje zaliha i vrijeme dio su autentificiranog šifriranog zapisa.
- Backup sadržaj v2: DEMO računi i sekvence, stanje i kretanje zaliha, CIS testni dnevnik, provjera kontinuiteta brojeva i salda, kompatibilnost uvoza v1.
- Prijenosni šifrirani backup radnog prostora (nacrti, katalog, profil i postavke); vraćanje samo u prazan radni prostor, bez izvoza certifikata i dnevnika. AES-256-GCM i PBKDF2-HMAC-SHA256, Android 8+, unit testovi.
- Kontrolirana ručna objava tehničkog testnog izdanja samo s glavne grane nakon prolaska CI-ja i provjere obveznih priloga, originalnog brendinga i snimki.
- Serverski CLI za nedestruktivne, idempotentne SQL migracije s evidencijom SHA-256, zaključavanjem i integracijskim testovima.
- CycloneDX 1.6 SBOM iz razriješenih Android runtime ovisnosti za debug, demo i release; uključen u kontrolne otiske kandidata.
- Zasebne akcije otvaranja i preuzimanja javnih cjenika, stabilne poveznice na prikazanu verziju.
- Stroga validacija parametara preuzimanja i JSON Content-Type; regresijski testovi.
- Automatizirano pakiranje izvornog koda, weba, servera, baze, brendinga i stvarnih snimki Android emulatora. Paketi kandidata ne objavljuju se automatski kao izdanje dok nisu provjereni svi obvezni prilozi.
- Evidencija SHA-256 dostavljenih vizualnih referenci. Originalni PNG još nisu u repozitoriju.

## 0.1.0 — 27.11.2026.
- Testni APK, DEMO APK, nepotpisani AAB, izvorni kod i snimke emulatora.
- Fiskalizacija i eRačuni nisu verificirani za stvarno poslovanje.

### Zakonski katalog — datumski intervali

- Kotlin i PHP koriste zajednički katalog s početkom uključivo i završetkom isključivo. Podržane su odvojene revizije unutar iste godine; praznine zahtijevaju pregled. Postojeća pravila i identifikatori 2026./2027. ostaju nepromijenjeni.
- Dodani su sintetički regresijski testovi strukture kataloga; produkcijsko odobrenje nije dodano.

### Zakonska evidencija i regresija

- Ispravljeni preostali godišnji pristupi katalogu u fiskalnom outboxu i DEMO sinkronizaciji (Android/PHP).
- Dodana migracija 013 i HMAC autentificirani F2 EDUC snapshot pravila/odluke u istoj transakciji. Postojeći dokumenti se ne mijenjaju; nema produkcijske autorizacije.
- PHP i Kotlin provjeravaju 10.276 odluka prema istom determinističkom kontrolnom sažetku.

### Regulatorni integritet

- Ispravljen Android compile pad u PaymentPreparationStore.
- Dodan offline verifier potpisane povijesti s neovisnim latest checkpointom i sintetički testovi.
- Novi DEMO payment Room payload sadrži snapshot izvora, intervala i vrste roka; postojeći zapisi ostaju nepromijenjeni.

- Room schema 11: aditivna migracija i zasebni šifrirani DEMO legal decision ledger, uključujući backup/restore i legacy kompatibilnost.

- Objedinjeni računovodstveni pregled razdoblja, usklađenje bankovnih priljeva s potvrdama i CSV sažetak bez osobnih identifikatora.
