# Objavljivanje testnog izdanja

CI na pull requestu provjerava Android, emulator, MySQL i MariaDB te priprema pakete kandidata. Kandidat nije objavljeno GitHub izdanje.

Nakon spajanja verificiranog PR-a, workflow na main grani automatski pokušava objaviti tehničko izdanje; ručno pokretanje s opcijom publish ostaje dostupno. Workflow ponovno izvršava provjere i neće zamijeniti postojeće izdanje ili objaviti zastarjeli commit.

Obvezni uvjeti: svi paketi, provjereni SHA-256, čitljive ZIP/APK/AAB arhive, originali u brending/originals/01 i brending/originals/02, SHA-256 manifesti oba izvorna paketa (svi preneseni originali, uz evidentirani hash izvornog ZIP-a), te stvarne snimke Androida, weba i administracije. Web/admin snimke moraju biti trajno spremljene u screenshots/actual/web i screenshots/actual/admin. Nemojte koristiti dizajnerske koncepte kao snimke aplikacije. UPGRADE.md je obvezan prilog. Kontrola objave odbija ZIP zapise s nesigurnim putanjama, simboličkim poveznicama ili dupliciranim imenima te provjerava potpunost oba manifesta i otiske svih originala. Testovi koriste sintetičke arhive i ne potvrđuju izgled ni vjerodostojnost originala. Automatska provjera prisutnosti datoteka ne potvrđuje autentičnost ili pixel-perfect podudarnost; potrebno je pregledati stvarne slike.

Objava je isključivo tehničko testno izdanje (prerelease). Ne potvrđuje fiskalizacijsku autorizaciju, sigurnosni audit ni spremnost za poslovanje. Android SBOM pokriva runtime ovisnosti, ne potpuni serverski i build inventar.

Release package job now queries OSV for the exact resolved runtime CycloneDX package URLs and emits `FiskAI-runtime-osv.json`; incomplete/paginated responses are verified and matching advisories block candidate packaging. The SBOM and audit report are retained even on failure where available. This covers known Android runtime advisories only, not complete build-tool, operating system, PHP, dead-code or semantic-clone audits.

Current web/admin capture source: the MySQL CI job executes actual Chromium on disposable loopback TLS infrastructure and synthetic price data, exercises unauthorized access, CSRF, administrator publication and public download, and uploads `FiskAI-real-web-admin`. Release assembly requires both fresh web/admin PNGs from the same workflow instead of stale checked-in screenshots. Android captures and original branding package/manifests remain mandatory. Manual pixel-perfect comparison and production deployment are separate gates; the first successful browser execution is not yet verified.

Kandidat mora sadržavati zaseban CycloneDX inventar stvarnih Gradle buildscript i annotation processor ovisnosti, inventare oba CI serverska okruženja te izvještaje testiranja, sigurnosne evidencije i regulatornih kriterija. Ti izvještaji izričito ograničavaju doseg tehničke provjere i nisu potvrda dovršenog sigurnosnog ili zakonskog audita.

Zasebna oznaka v0.1.1-preview.1 dopuštena je za razvojni pregled kad paket 01 u cijelosti nedostaje. Svi tehnički, integritetski, audit i screenshot kriteriji ostaju obvezni; paket 02 mora biti potpun. Djelomičan ili izmijenjen paket 01 ne prolazi. Konačna oznaka v0.1.1 i dalje zahtijeva oba originalna paketa. Preview nije potvrda svih 19 modula ni produkcijske spremnosti.
