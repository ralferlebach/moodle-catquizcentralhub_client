# Changelog – catquizcentralhub_client

## 2026102800 – local_catquiz #65, Re-Audit 27.10.2026

- Neu `tests/local/egress_test.php`: Ein ausgeschalteter Knoten sendet nachweislich nichts. Gezählt wird mit einer
  vorgemerkten Antwort von `curl::mock_response()`, nicht aus dem Quelltext gelesen. Geprüft werden der Task, der
  direkt aufgerufene `response_submitter` und `fetch_parameters`. Das gilt auch, wenn Zugangsdaten und Skalenliste
  gesetzt bleiben und auch nach „an, dann aus“. Eine Skala außerhalb der Liste wird abgewiesen, die erlaubte erreicht
  den Hub (Gegenprobe). Zahntest ohne Schalterprüfung in `fetch_parameters`: rot.
- Am Code ändert sich nichts.
