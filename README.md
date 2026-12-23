# SLA Telemetry (GLPI 11 Plugin)

Plugin **só de leitura** (*read-only*) para o GLPI 11 que reconstrói a linha temporal de estados de tickets a partir de `glpi_logs`, audita tempos ativos, pausas e datas-limite de **SLA (TTR/TTO)** e **OLA (TTR/TTO)** face aos valores persistidos em `glpi_tickets`, e compara desempenho em lote entre tickets cumpridos, em curso e falhados (via CLI e interface web).

## Requisitos

* **GLPI:** 11.0.x (validado em 11.0.13)
* **PHP:** 8.2+ (validado em 8.2–8.5 via GitHub Actions CI)

## Âmbito e transparência técnica

* Reconstrói de forma independente a linha temporal de estados e os acumuladores de tempo ativo/pausa a partir de `glpi_logs` (`id_search_option = 12`, `linked_action = 0`).
* Para projeção de calendários e cálculo da data-limite a partir dos acumulados reconstruídos, reutiliza os métodos do núcleo do GLPI (`LevelAgreement::getActiveTimeBetween()` e `LevelAgreement::computeDate()`).
* Operação estritamente só de leitura (não escreve em `glpi_tickets` nem gera entradas no histórico).
* Tratamento *fail-closed* isolado por ticket: registos malformados, não numéricos ou cronologicamente inconsistentes em `glpi_logs` invalidam apenas a linha temporal desse ticket e devolvem `sem dados`.

## Funcionalidades (`v0.4.0`)

* **Diagnóstico por ticket (`src/TicketTab.php`):** separador **SLA Telemetry** restrito à interface técnica (`central`) e a utilizadores com `Ticket::canViewItem()`. Contas `Self-Service` (`helpdesk`) não têm acesso.
* **Motor isolado e otimizado (`src/SlaCalculator.php`):** suporte a **SLA TTR**, **SLA TTO**, **OLA TTR** e **OLA TTO**, pausas em `Pending`, reaberturas após `Solved` (alinhado com `CommonITILObject::prepareInputForUpdate()`), calendários 24×7, horário útil e calendário herdado da entidade (`use_ticket_calendar = 1`).
* **Auditoria em lote sem N+1 (`src/BatchAnalyzer.php`):** *prefetch* de `glpi_logs` em blocos de 500 tickets (`WHERE items_id IN (...)`), avaliação seletiva do acordo pedido e cache em memória de acordos/calendários.
* **Relatório web (`front/audit.php` + `src/AuditReport.php`):** acessível em **Assistance → SLA Telemetry Audit**, restrito a `central` + `Ticket::READALL`, com isolamento automático pelas entidades ativas da sessão (`$_SESSION['glpiactiveentities']`), filtros (acordo, estado, intervalo de datas, limite) e exportação JSON.
* **Comando CLI (`src/Console/AuditCommand.php`):** `plugins:slatelemetry:audit` com saída em tabela ou JSON.
* **Testes automatizados e CI (`tests/SlaCalculatorTest.php` + `.github/workflows/ci.yml`):** 40 asserções em PHP puro executadas automaticamente em PHP 8.2, 8.3, 8.4 e 8.5.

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
| Auditoria CLI + Relatório Web (`front/audit.php`) | `sla_ttr`, `ola_ttr`, `sla_tto` | 3/3, 1/1, 1/1 exatos | Tabela + JSON | 0 desvios | `0 s` |
| Acesso `Self-Service` (`helpdesk`) no separador e em `front/audit.php` | Permissões | N/A | Oculto / bloqueado | Bloqueado | Validado |

## Instalação

1. Copiar ou clonar o repositório para `<glpi_root>/plugins/slatelemetry`.
2. Ativar em **Setup → Plugins → SLA Telemetry**.

## Licença

GPLv3+ — ver ficheiro `LICENSE`.
