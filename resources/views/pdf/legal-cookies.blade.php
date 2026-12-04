<!DOCTYPE html>
<html lang="hr">
<head>
    <meta charset="UTF-8">
    <title>Politika kolačića - ZNR Lider</title>
    <style>
        @page {
            margin: 24mm 18mm;
        }
        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 10.5px;
            line-height: 1.45;
            color: #111827;
        }
        h1 {
            font-size: 20px;
            margin-bottom: 4px;
        }
        h2 {
            font-size: 13px;
            margin-top: 14px;
            margin-bottom: 4px;
        }
        p {
            margin: 0 0 7px 0;
        }
        ul {
            margin-top: 4px;
            margin-bottom: 8px;
        }
        li {
            margin-bottom: 2px;
        }
        .meta {
            color: #4b5563;
            margin-bottom: 14px;
            font-size: 10px;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 8px;
            margin-bottom: 10px;
            font-size: 9px;
        }
        th, td {
            border: 1px solid #d1d5db;
            padding: 6px;
            text-align: left;
            vertical-align: top;
        }
        th {
            background-color: #f3f4f6;
        }
        tr {
            page-break-inside: avoid;
        }
        .footer {
            margin-top: 18px;
            padding-top: 8px;
            border-top: 1px solid #d1d5db;
            font-size: 9px;
            color: #4b5563;
        }
    </style>
</head>
<body>
<h1>Politika kolačića</h1>

<div class="meta">
    {{ config('legal.provider_name') }} |
    Verzija {{ config('legal.cookies_version') }} |
    Stupa na snagu {{ config('legal.effective_date') }} |
    Ispisano {{ now()->format('d.m.Y. H:i') }}
</div>

<h2>1. Što su kolačići</h2>
<p>
    Kolačići su male tekstualne datoteke koje se pohranjuju na uređaj korisnika
    prilikom korištenja web stranice ili aplikacije. Koriste se radi ispravnog rada
    sustava, sigurnosti, prijave korisnika i poboljšanja korisničkog iskustva.
</p>

<h2>2. Koje kolačiće koristi ZNR Lider</h2>
<p>
    ZNR Lider trenutno koristi samo nužne kolačiće potrebne za prijavu, sigurnost
    sesije, zaštitu korisničkog računa i ispravan rad aplikacije.
</p>

<h2>3. Nužni kolačići</h2>
<p>
    Nužni kolačići omogućuju osnovne funkcionalnosti aplikacije, uključujući:
</p>

<ul>
    <li>prijavu korisnika u sustav,</li>
    <li>održavanje korisničke sesije,</li>
    <li>zaštitu od CSRF napada,</li>
    <li>sigurnost korisničkog računa,</li>
    <li>ispravan rad obrazaca i administracijskog sučelja.</li>
</ul>

<p>
    Bez nužnih kolačića aplikacija ne može pravilno raditi.
</p>

<h2>4. Primjeri nužnih kolačića</h2>

<table>
    <thead>
        <tr>
            <th>Naziv kolačića</th>
            <th>Svrha</th>
            <th>Trajanje</th>
        </tr>
    </thead>
    <tbody>
        <tr>
            <td>XSRF-TOKEN</td>
            <td>Zaštita obrazaca i zahtjeva od CSRF napada.</td>
            <td>Trajanje sesije / prema postavkama aplikacije.</td>
        </tr>
        <tr>
            <td>znr_lider_session ili laravel_session</td>
            <td>Održavanje prijave korisnika i sigurnosti sesije.</td>
            <td>Trajanje sesije / prema postavkama aplikacije.</td>
        </tr>
    </tbody>
</table>

<h2>5. Analitički kolačići</h2>
<p>
    ZNR Lider trenutno ne koristi analitičke kolačiće.
</p>
<p>
    Ako se u budućnosti uključe analitički alati, primjerice Google Analytics,
    Matomo, Microsoft Clarity ili slični alati, korisnik će biti jasno obaviješten.
    Kada je potrebna privola, korisniku će biti omogućeno prihvaćanje ili odbijanje
    takvih kolačića.
</p>

<h2>6. Marketinški kolačići</h2>
<p>
    ZNR Lider trenutno ne koristi marketinške kolačiće niti kolačiće za ciljano
    oglašavanje.
</p>

<h2>7. Kolačići trećih strana</h2>
<p>
    Ako aplikacija u budućnosti bude koristila vanjske servise, video sadržaje,
    karte, analitiku, sustave podrške ili druge integracije, ti servisi mogu koristiti
    vlastite kolačiće.
</p>
<p>
    ZNR Lider nije odgovoran za kolačiće i pravila privatnosti trećih strana.
    Korisnik se treba upoznati s pravilima tih vanjskih servisa.
</p>

<h2>8. Upravljanje kolačićima</h2>
<p>
    Korisnik može upravljati kolačićima putem postavki svojeg internetskog preglednika.
    Preglednik omogućuje brisanje, blokiranje ili ograničavanje kolačića.
</p>
<p>
    Ako korisnik onemogući nužne kolačiće, aplikacija se možda neće moći pravilno
    koristiti, uključujući prijavu, rad obrazaca i sigurnosne funkcije.
</p>

<h2>9. Promjene Politike kolačića</h2>
<p>
    ZNR Lider može povremeno ažurirati ovu Politiku kolačića radi tehničkih promjena,
    zakonskih obveza ili promjena u načinu korištenja kolačića.
</p>
<p>
    Nova verzija bit će objavljena u sustavu ili na web stranici.
</p>

<h2>10. Kontakt</h2>
<p>
    Za sva pitanja vezana uz kolačiće korisnik se može obratiti na:
</p>

<p>
    {{ config('legal.provider_email') }}<br>
    {{ config('legal.provider_phone') }}
</p>

<div class="footer">
    {{ config('legal.provider_name') }} · OIB {{ config('legal.provider_oib') }} ·
    {{ config('legal.provider_address') }} · {{ config('legal.provider_email') }}
</div>
</body>
</html>
