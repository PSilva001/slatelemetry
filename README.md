# SLA Telemetry (GLPI 11 Plugin)

Plugin **só de leitura** (*read-only*) para o GLPI 11 que reconstrói a linha temporal de estados de tickets a partir de `glpi_logs`, audita os tempos ativos, pausas e datas-limite de **SLA (TTR/TTO)** e **OLA (TTR/TTO)** face aos valores persistidos em `glpi_tickets`, e compara desempenho em lote entre tickets cumpridos, em curso e falhados.

## Requisitos

* **GLPI:** 11.0.x (validado em 11.0.13)
* **PHP:** 8.2+ (validado em 8.5.13)

## Âmbito e transparência técnica

* O plugin reconstrói de forma independente a linha temporal de estados e os acumuladores de tempo ativo/pausa a partir de `glpi_logs` (`id_search_option = 12`, `linked_action = 0`).
* Para projeção de calendários e cálculo da data-limite a partir dos acumulados reconstruídos, reutiliza os métodos do núcleo do GLPI (`LevelAgreement::getActiveTimeBetween()` e `LevelAgreement::computeDate()`).
* Operação estritamente só de leitura (não escreve em `glpi_tickets` nem gera entradas no histórico).
* Tratamento *fail-closed*: registos malformados, não numéricos ou cronologicamente inconsistentes em `glpi_logs` invalidam a linha temporal e devolvem `sem dados` em vez de serem ignorados silenciosamente.

## Funcionalidades (`v0.3.0`)

* **Diagnóstico por ticket (`src/TicketTab.php`):** separador **SLA Telemetry** restrito à interface técnica (`Session::getCurrentInterface() === 'central'`) e a utilizadores com permissão de leitura (`Ticket::canViewItem()`). Utilizadores em `Self-Service` (`helpdesk`) não têm acesso.
* **Motor isolado (`src/SlaCalculator.php`):** suporte a **SLA TTR**, **SLA TTO**, **OLA TTR** e **OLA TTO**, incluindo pausas em `Pending`, tempo em `Solved` seguido de reabertura (alinhado com `CommonITILObject::prepareInputForUpdate()`), calendários 24×7, horário útil e calendário herdado da entidade (`use_ticket_calendar = 1`).
* **Auditoria e comparação em lote (`src/BatchAnalyzer.php` + `src/Console/AuditCommand.php`):** comando CLI `plugins:slatelemetry:audit` para verificar integridade (`0 s` vs. desvios) e comparar médias/medianas entre **Cumpridos (concluídos)**, **Em curso (no prazo)** e **Falhados (excedidos)**, com saída em tabela ou JSON.
* **Testes automatizados (`tests/SlaCalculatorTest.php`):** suite executável em PHP puro (33 asserções) para classificação de estados, pausas, reaberturas, fecho normal e comportamento *fail-closed*.

## Utilização CLI

~~~bash
# Auditoria SLA TTR em formato tabela
php bin/console plugins:slatelemetry:audit --agreement=sla_ttr

# Filtrar apenas tickets fechados num intervalo de datas
php bin/console plugins:slatelemetry:audit --agreement=sla_ttr --status=closed --since=2026-01-01 --until=2026-12-31

# Auditar OLA TTR ou SLA TTO e exportar em JSON
php bin/console plugins:slatelemetry:audit --agreement=ola_ttr --format=json
php bin/console plugins:slatelemetry:audit --agreement=sla_tto --entity=0 --limit=1000
~~~

## Testes automatizados

~~~bash
php tests/SlaCalculatorTest.php
~~~

## Matriz de validação (`GLPI 11.0.13`)

| Cenário testado | Acordo / Calendário | Pausa reconstruída vs. GLPI | Prazo GLPI | Prazo reconstruído | Diferença |
| :--- | :--- | :--- | :--- | :--- | :--- |
| Pausa em `Pending` + prazo excedido | SLA TTR 4h / `24x7` | `43 s` vs. `43 s` | `2026-12-23 02:41:13` | `2026-12-23 02:41:13` | `0 s` |
| Abertura fora de expediente + contagem em horário útil | SLA TTR 4h / `Útil 09-18` | `0 s` vs. `0 s` | `2026-12-23 13:00:00` | `2026-12-23 13:00:00` | `0 s` |
| Pausa `Pending` (`121 s`) + `Solved` com reabertura (`26 s`) | SLA TTR 4h / `Útil 09-18` | `147 s` vs. `147 s` | `2026-12-23 14:42:37` | `2026-12-23 14:42:37` | `0 s` |
| Pausa `Pending` (`121 s`) + `Solved` com reabertura (`26 s`) | OLA TTR 2h / `Útil 09-18` | `147 s` vs. `147 s` | `2026-12-23 12:42:37` | `2026-12-23 12:42:37` | `0 s` |
| TTO assumido na abertura (inalterado por pausas/reabertura) | SLA TTO 30m / `24x7` | N/A | `2026-12-23 11:10:10` | `2026-12-23 11:10:10` | `0 s` |
| Auditoria em lote (`plugins:slatelemetry:audit`) | `sla_ttr`, `ola_ttr`, `sla_tto` | 3/3, 1/1, 1/1 exatos | Tabela + JSON | 0 desvios | `0 s` |
| Acesso com conta `Self-Service` (`helpdesk`) | Permissões | N/A | Separador oculto | Bloqueado | Validado |

## Instalação

1. Copiar ou clonar o repositório para `<glpi_root>/plugins/slatelemetry`.
2. Ativar em **Setup → Plugins → SLA Telemetry**.

## Licença

GPLv3+ — ver ficheiro `LICENSE`.
