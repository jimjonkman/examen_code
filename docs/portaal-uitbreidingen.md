# Portaaluitbreidingen

## Bestaande installatie bijwerken

Bewaar `.env` en `APP_KEY`, maak een databaseback-up en voer `php scripts/migrate.php`
uit voordat je de nieuwe versie gebruikt. De migratie is herhaalbaar en behoudt accounts,
sollicitaties, documenten, werktijden en afspraken. Nieuwe installaties gebruiken
`php scripts/setup.php` en hebben geen aanvullende migratie nodig.

## Bedrijf en werkruimtes

Open als beheerder **Bedrijven & beheer → Beheren**. Bij **Werkruimtekleur** staan drie
tabbladen voor medewerker, beheerder en goedgekeurde sollicitant. Iedere rol heeft een
eigen hexkleur voor de zijbalk; de rolnaam blijft ook als tekst zichtbaar. De kalenderkleur
bepaalt de bolletjes rond beschikbare datums. De tekstkleur past zich aan voor contrast.

In hetzelfde scherm beheer je afdelingen. Non-actief sluit alleen nieuwe sollicitaties;
bestaande medewerkers, dossiers en afspraken blijven beschikbaar. Hernoemen verandert
de zichtbare naam en behoudt de interne koppelingen. Verwijderen kan als de afdeling
geen gekoppelde medewerkers of dossiers meer heeft; gebruik anders non-actief.

Ieder e-mailtype heeft eigen onderwerp- en berichtvelden. Lege velden gebruiken de
standaardtekst. Invulvelden zoals `{name}`, `{company_name}` en `{starts_at}` worden
automatisch vervangen. De werkelijke datum en tijd worden bij afspraakmails ook toegevoegd
als de eigen berichttekst `{starts_at}` niet bevat. Benodigde verificatie- en
wachtwoordlinks worden eveneens toegevoegd als het invulveld ontbreekt. Goedkeuring
heeft een apart sjabloon naast de uitnodiging voor medewerkers. De migratie neemt een
bestaand aangepast wachtwoordsjabloon ook over als goedkeuringssjabloon.
De mailworker blijft nodig voor aflevering.

## Afdelingslinks op de bedrijfswebsite

Bij **Bedrijven & beheer → Beheren → Afdelingen beheren** staat per afdeling een
sollicitatielink met een kopieerknop. Gebruik die link voor de betreffende vacature
of afdelingsknop op de gewone bedrijfswebsite. Lokaal ziet de link er bijvoorbeeld zo uit:

```text
http://127.0.0.1:8080/apply.html?company=scabro&department=assembly-technician
```

Het portaal toont de gekozen afdeling als een vast tekstveld. De sollicitant kan de
afdeling niet in het formulier wijzigen. De server leidt de toegestane functie af uit
de afdeling in de link en weigert een ingestuurde functie van een andere afdeling.
Bij **open/intern** blijft alleen de keuze tussen een open sollicitatie en een MBO/HBO-stage
beschikbaar; beide vallen onder dezelfde vaste afdeling.

Een onbekende, verwijderde of non-actieve afdeling accepteert geen sollicitaties via
de link. Hernoemen behoudt de link, omdat de afdelingscode gelijk blijft. De algemene
sollicitatielink zonder `department` blijft het formulier met vrije afdelingskeuze openen.

Stel bij publicatie `APP_URL` in op het openbare HTTPS-adres van dit portaal. De
kopieerbare links gebruiken dat adres; `127.0.0.1` werkt alleen op de lokale computer.
Bij het wijzigen van de bedrijfsslug of het portaaladres moeten de links op de
bedrijfswebsite worden bijgewerkt.

## Medewerkers

Klik linksonder op je naam voor **Account-instellingen**. Wijzig hier je wachtwoord met
bevestiging van je huidige wachtwoord, kies je afdeling en stel je weekrooster in.
Een pauze splitst beschikbare werktijd in twee blokken. Begin- en eindtijden zijn tot
op de minuut instelbaar; gesprekken duren 30 minuten. Bestaande afspraken veranderen
niet wanneer het rooster wijzigt.

Sollicitaties tonen alleen dossiers van je eigen afdeling. In een dossier kun je PDF's
online openen of downloaden en interne notities toevoegen. Notities zijn niet beschikbaar
voor sollicitanten. DOCX-bestanden blijven downloads.

Onder **Mijn gesprekken** staat een eventueel bericht van de sollicitant nadrukkelijk
bij de afspraak. Na de eindtijd kun je het gesprek positief afronden of afwijzen.
Na een positief eerste gesprek verschijnt **Tweede gesprek inplannen**. Je kiest een
beschikbaar moment; de uitnodiging en de agenda-afspraak krijgen automatisch die datum
en tijd. Alleen de toegewezen medewerker plant deze tweede ronde. Na afwijzing kan
geen volgend gesprek worden geboekt en staat de afwijzingsmail automatisch klaar.

## Beheerders

**Sollicitaties** en **Alle gesprekken** tonen alle afdelingen van het geselecteerde
bedrijf. De beheerder kan dossiers, documenten, interne notities en afspraakberichten
inzien. De afdelingsmedewerker verzorgt de beoordeling en vervolgplanning.

**Feedback & inzicht** toont gemiddelden van communicatie, duidelijkheid en respectvolle
behandeling op een schaal van 1–5, zowel per bedrijf als per medewerker, plus opmerkingen.
Dit scherm en de achterliggende API zijn alleen voor beheerders beschikbaar.

## Sollicitanten en verwijdering

Een sollicitant kiest een eerste gesprek op een dag met een gekleurd bolletje en kan
een bericht toevoegen, bijvoorbeeld over vervoer of toegankelijkheid. Na een afgelopen
gesprek kan eenmaal feedback worden ingestuurd. Het overzicht blijft beschikbaar na
een afwijzing voor sollicitanten die hun account al hebben geactiveerd.

Een statusvraag gaat via e-mail naar de behandelaar, of naar actieve medewerkers van
de afdeling als er geen behandelaar beschikbaar is. De knop wordt na twee werkdagen
beschikbaar sinds de laatste aanvraag, beoordeling of statusvraag. Werkdagen zijn
maandag tot en met vrijdag op dezelfde lokale tijd; feestdagen worden niet apart geteld.

**Sollicitant verwijderen** verwijdert het account, documenten, notities, feedback,
tokens, afspraken en relevante outboxkopieën. De sollicitant kan ook het eigen account
verwijderen met wachtwoordbevestiging. Alleen de genormaliseerde naam en het e-mailadres
blijven per bedrijf zes kalendermaanden bewaard, met een vervaldatum. Een overeenkomst op
e-mailadres **of** volledige naam blokkeert opnieuw solliciteren; dit kan ook personen
met dezelfde volledige naam raken. Verlopen registraties blokkeren niet en worden met
`php scripts/cleanup.php` gewist. Plan cleanup periodiek om ze daadwerkelijk te verwijderen.
