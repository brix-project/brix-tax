# Tax

## Installation

Requires PHP 8.5, the PHP readline extension and `pdftotext` (`poppler-utils`).


## Zahlungszuordnung für Eingangs- und Ausgangsrechnungen

EUR-Zahlungszuordnungen stehen in `buchung_ausgangsrechnungen.csv` bzw.
`buchung_eingangsrechnungen.csv`. Ausgangsrechnungen werden über ihre
Rechnungsnummer, Eingangsrechnungen über ihren relativen Dokumentenpfad
identifiziert. Zahlungsreste berücksichtigen beide Tabellen. Beleg-YAMLs
enthalten keine Zahlungszuordnungen.

```bash
brix tax scan
brix tax payments_scan
brix tax bookings_scan
brix tax bookings_scan inbound
brix tax bookings_scan outbound
```

Der Belegscan liest und schreibt keine Payments oder Buchungstabellen.
Der Buchungsscan verarbeitet standardmäßig beide Richtungen getrennt.
Alternativ ist `--direction inbound|outbound` zulässig. Mehrdeutige
Referenzen, die zu beiden Richtungen passen, bleiben unzugeordnet.
`--reconnect` baut automatische Zuordnungen neu auf; manuelle bleiben
erhalten. Fremdwährungszuordnungen bleiben bis zu einer separaten
Umstellung in den Legacy-Spalten von `payments.csv`. EUR-Eingangsbelege
mit solchen Links sind von neuen automatischen Buchungen ausgeschlossen.

### Einmaliges Upgrade

Vor dem Upgrade eine Sicherung der Beleg-YAMLs und `payments.csv`
erstellen. Reguläre CLI-Kommandos brechen ab, solange ein Beleg den
alten `payments`-Key enthält. Keine anderen Scan- oder Buchungsprozesse
parallel ausführen.

```bash
brix tax upgrade
brix tax bookings_scan
```

`upgrade` entfernt den gesamten `payments`-Key aus allen Beleg-YAMLs
und leert für EUR-Ausgangsrechnungen die zugehörigen Legacy-Felder
`invoiceFile` und `invoiceDiff` in `payments.csv`. Nicht eindeutig
zuordenbare Alt-Links werden gemeldet und nicht gelöscht.
EUR-Eingangsrechnungslinks werden mit ihrem bisherigen Zahlungsbetrag
als automatische Buchungen übernommen und anschließend aus den Legacy-Feldern
entfernt. Fremdwährungslinks, Banktransaktionen und andere CSV-Spalten
bleiben erhalten. Die Übernahme ist bei einem erneuten Upgrade idempotent.
Ausgangszuordnungen werden weiterhin neu aufgebaut.

`bookings_scan` berechnet automatische Buchungen aus den vorhandenen Belegen
und Bankdaten neu. Bei gleicher Datenlage entstehen dieselben Zuordnungen;
uneindeutige oder nicht mehr vollständig zuordenbare Zahlungen bleiben offen.
Der Dokumentenscan führt keine Buchungsautomatik aus.

### Offene Beträge und Export

```bash
brix tax payment_list outbound 2026
brix tax payment_list outbound 2026 yes
brix tax payment_list inbound 2026 yes
brix tax unassigned_payments
brix tax export_open_invoices
```

Die Beleganzeige zeigt Bankzahlungen (`Amount Paid`), interne Buchungen
(`Internal Amount`), den gesamten Ausgleich (`Amount Settled`) und
den offenen Betrag (`Open`). Alle Werte werden aus den aktuellen Buchungen
berechnet, nicht im Beleg gespeichert.
Der optionale dritte Parameter `yes` beschränkt die Liste auf offene
Rechnungen des ausgewählten Jahres, einschließlich Teilzahlungen.
Die Monatstabelle endet mit einer `Total`-Zeile für die angezeigten Belege.

`unassigned_payments` zeigt vollständig oder teilweise unzugeordnete
EUR-Zahlungen mit Originalbetrag, gebuchtem Betrag und Restbetrag.
Überzahlungen bleiben als verfügbarer Zahlungsrest erhalten.

`export_open_invoices` schreibt `open_invoices.csv` in das konfigurierte
Exportverzeichnis (`tax.export_dir`). Enthalten sind ausschließlich
Ausgangsrechnungen mit positivem offenem Restbetrag, auch aus Vorjahren
und vor Fälligkeit. Vollständig ausgeglichene Rechnungen, Überzahlungen,
Gutschriften und Fremdwährungsbelege fehlen. Bei leerem Ergebnis enthält
die CSV weiterhin die Spaltenüberschriften.

### AI-gestützte manuelle Buchung

```bash
brix tax autobuchung X-12345
brix tax autobuchung --year 2026
```

Ohne `--year` ist genau eine Belegnummer als Positionsargument erforderlich.
Auch eine vierstellige Nummer gilt dabei als Belegnummer. Mit `--year` werden
alle offenen EUR-Ausgangsrechnungen des Rechnungsjahres nach Fälligkeit geprüft;
eine zusätzliche Belegnummer ist nicht zulässig. Der Einzelmodus bleibt
interaktiv, auch ohne Treffer.

Im Sammelmodus wird vor jeder Suche eine Log-Zeile mit Fortschritt,
Rechnungsnummer, Empfänger, Rechnungsdatum, Fälligkeit, Betrag,
Bankzahlungen, internen Buchungen und offenem Rest ausgegeben.
Das Ergebnis wird an dieselbe Zeile angehängt. Ohne wirksamen
Buchungsvorschlag folgt die nächste Rechnung ohne Dialog oder AI-Text.
Auch eine mögliche Kleinbetragsausbuchung öffnet den Dialog. Enter
speichert nur den bestätigten Vorschlag. `/skip` überspringt die
aktuelle Rechnung; `/abort` oder EOF beendet den gesamten Durchlauf.
Am Ende wird eine Statistik ausgegeben. Ein technischer Fehler bricht
den Durchlauf ab; bereits bestätigte Buchungen bleiben erhalten.

Die Konsole nutzt Phore AI Harness (`phore/ai-harness:dev-main`).
Der OpenAI-Key wird wie bei der Harness üblich aus `OPENAI_API_KEY`
oder dem Keystore (`/var/run/secrets/open_ai`) geladen.
Belegdaten und die angefragten Zahlungsinformationen werden an den
konfigurierten AI-Provider übermittelt. Nur bei entsprechender
Datenfreigabe verwenden.

Die AI sucht nach Rechnungsnummer, Empfänger, Datum, Betrag und
Zahlungstext; mehrere PCRE-Ausdrücke können per AND/OR kombiniert werden.
Die Suche kann auf offene Zahlungen einschließlich Teilzuordnungen
beschränkt werden. Die AI zeigt einen Vorschlag oder meldet, dass
keine belastbare Zuordnung gefunden wurde.

Im interaktiven Terminal:

- `Suche auch im Vormonat nach /Musterfirma/i` — Vorschlag neu erstellen.
- `Ordne 39,98 EUR der Zahlung P-ABCDE-2026 zu` — Vorschlag ändern.
- `Buche die verbleibenden 2 Cent auf ROUNDING, Grund: Rundungsdifferenz`
  — interne Differenzbuchung vorschlagen.
- `/bad-debt Buche den offenen Rest als Forderungsausfall, Grund: uneinbringlich`
  — Forderungsausfall ausdrücklich für diesen Vorschlag erlauben.
- Leere Eingabe (Enter) — den vollständigen angezeigten, validierten
  Vorschlag speichern. Ohne gültigen Vorschlag wird nichts geschrieben.
- `/storno Auftrag zurückgezogen` — Storno vorschauen; Enter bestätigt,
  jede andere Eingabe oder EOF bricht ohne Speicherung ab.
- `/keep-open` — automatisch vorgeschlagene Kleinbetragsausbuchung
  entfernen; nur die Zahlung nach erneuter Bestätigung buchen.
- `/abort` oder EOF (Ctrl-D) — abbrechen, ohne zu speichern.

Für jede weitere Revision mit Forderungsausfall muss `/bad-debt` erneut
angegeben werden. Die AI hat keine Schreib-Tools; nur die bestätigende
Terminal-Eingabe speichert. Vor Speicherung werden Beträge und verfügbare
Zahlungsreste gegen den aktuellen Stand erneut geprüft.

### Buchungstabelle

| Spalte | Bedeutung |
| --- | --- |
| bookingId | Eindeutige sechsstellige alphanumerische Buchungs-ID |
| invoiceNumber | Rechnungsnummer |
| invoiceFile | Relativer Belegpfad bei Eingangsrechnungen; leer bei Ausgangsrechnungen |
| paymentId | ID einer Banktransaktion; leer bei internem Konto |
| internalAccount | `ROUNDING`, `BAD_DEBT` oder `PAYMENT_DIFFERENCE`; leer bei Banktransaktion |
| amount | Vorzeichenbehafteter EUR-Betrag mit zwei Nachkommastellen (z. B. `39.98`) |
| bookingDate | Zahlungsdatum bzw. Datum der internen Buchung |
| origin | `automatic` oder `manual` |
| comment | Begründung; bei internen Buchungen Pflicht |

Beispiel: Rechnung X-12345 über 100 EUR, Bankzahlungen über 60 EUR und
39,98 EUR, Differenzbuchung über 2 Cent:

```csv
bookingId,invoiceNumber,paymentId,internalAccount,amount,bookingDate,origin,comment
B4J9K2,X-12345,P-ABCDE-2026,,60.00,2026-07-01,manual,
F7C3W8,X-12345,P-FGHIJ-2026,,39.98,2026-07-05,manual,
R2A6Q5,X-12345,,ROUNDING,0.02,2026-07-05,manual,Rundungsdifferenz
```

Mehrere Zeilen können dieselbe Rechnung oder dieselbe Zahlung referenzieren.
Rückzahlungen werden mit negativem Betrag gebucht. Die Automatik verteilt
eindeutig referenzierte Sammelzahlungen, wenn die offenen Rechnungen
vollständig abgedeckt werden können. Mehrdeutige Teil-Sammelzahlungen werden
nicht geraten. Interne Konten werden nicht durch `bookings_scan` gebucht.

Bei jedem neuen automatischen Lauf werden nur `automatic`-Zeilen neu
aufgebaut. `manual`-Zeilen bleiben erhalten. Die vollständige CSV wird
erst nach erfolgreichem Aufbau im Speicher atomar ersetzt.

Falsche manuelle Zuordnungen können bei gestoppten Buchungsprozessen direkt
in der CSV korrigiert oder entfernt werden. Eine korrigierte automatische
Zuordnung muss als `manual` markiert sein, wenn sie den nächsten Scan
überdauern soll. Keine Währungsumrechnung oder steuerliche Sonderbehandlung; die Tabelle
dient der Zahlungszuordnung und ersetzt kein Buchhaltungsjournal.
Stornos werden ausschließlich in den Belegmetadaten gespeichert.

Für Eingangsrechnungen sind Bankabgänge negativ und Rückerstattungen positiv.
Die Beleganzeige normalisiert den offenen Betrag auf die Rechnungsrichtung.
AI-gestützte manuelle Buchungen und interne Ausbuchungen bleiben auf
Ausgangsrechnungen beschränkt.

## Kleinbetragsausbuchung

`autobuchung` ergänzt eine eindeutige Bank-Teilzahlung (auch bereits
zugeordnete Zahlungen) um `PAYMENT_DIFFERENCE`, wenn der offene Rest
positiv, kleiner als 5 % des ursprünglichen Rechnungsbetrags und maximal
10 EUR ist. Beispiel: 1.000 EUR Rechnung, 990 EUR Bankzahlung, 10 EUR
Ausbuchung. Der PHP-Code berechnet den Betrag centgenau; die AI darf
dieses Konto nicht selbst vorschlagen. Erst Enter speichert die
angezeigte Buchung. Mit `/keep-open` kann der Rest offen bleiben.
Keine Ausbuchung ohne Bankzahlung, bei Rückzahlungen, Gutschriften oder
in Kombination mit anderen internen Konten.

Bei einer Nachzahlung bleibt diese zunächst unzugeordnet. Die
Kleinbetragsausbuchung kann mit einer negativen Gegenbuchung
zurückgenommen werden; anschließend die Zahlung neu zuordnen:

```bash
brix tax undo_payment_difference X-12345 "Nachzahlung"
brix tax autobuchung X-12345
```

Der normale Zeitraumexport enthält `zahlungsdifferenzen.csv` mit
Buchungs-ID, Rechnungsnummer, Buchungsdatum, Konto, Betrag und Grund.
Ausbuchungen sind positiv, Rücknahmen negativ. Rechnungs-YAML,
Originalbeleg, Bankdaten und Steuerjournal bleiben unverändert;
die steuerliche Einordnung erfolgt durch den Steuerberater.

## Ausgangsrechnung stornieren

```bash
brix tax cancel X-12345 "Auftrag zurückgezogen"
# Oder in autobuchung X-12345: /storno Auftrag zurückgezogen
```

Nur positive EUR-Ausgangsrechnungen ohne bestehende Bank- oder interne
Buchungen sind stornierbar. Der CLI-Befehl speichert das aktuelle Datum
und den Pflichtgrund als `cancelledAt` und `cancellationReason` in der
`.tax.yml`. Originalbeleg, Beträge und Zahlungsdaten bleiben unverändert.
Storno nicht durch parallele Belegscans oder direkte YAML-Änderungen
auslösen. Eine erneute Stornierung wird abgelehnt.

Die Rechnung bleibt mit Status `cancelled` sichtbar, hat keinen offenen
Betrag und wird von automatischen und manuellen Buchungen ausgeschlossen.
Spätere Bankzahlungen mit Stornoreferenz bleiben unzugeordnet.

Das Journal enthält die Originalbuchung und die negative Gegenbuchung
`STORNO-<Rechnungsnummer>` zum Stornodatum. Die Auswertungen berücksichtigen
beide Einträge im jeweiligen Zeitraum. Der Export enthält außerdem
`stornos.csv` mit negativen Beträgen, Grund und Referenz auf den
Originalbeleg im Ordner `stornos/`, auch bei Rechnungen aus Vorjahren.
Das ist eine interne Auswertungsbuchung, kein neu ausgestellter Stornobeleg.

## Tests

Mit installierten Composer-Abhängigkeiten unter PHP 8.5:

```bash
php -d zend.assertions=1 tests/Manager/DocumentsManagerTest.php
php tests/Manager/ReceivableBookingsTest.php
```

Die Tests verwenden temporäre Beleg- und Zahlungsdateien; sie benötigen
keinen AI-Provider-Call und verändern keine produktiven Buchungsdaten.
