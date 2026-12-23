# SLA Telemetry (GLPI 11 Plugin)

Plugin **só de leitura** (*read-only*) para o GLPI 11 que reconstrói a linha temporal de estados de um ticket a partir de `glpi_logs` e audita os tempos ativos, pausas e datas-limite de **SLA (TTR/TTO)** e **OLA (TTR/TTO)** face aos valores persistidos pelo GLPI em `glpi_tickets`.

## Requisitos

* **GLPI:** 11.0.x (validado em 11.0.13)
* **PHP:** 8.2+ (validado em 8.5.13)

## Âmbito e transparência técnica

* O plugin reconstrói de forma independente a linha temporal de estados e os acumuladores de tempo ativo/pausa a partir de `glpi_logs` (`id_search_option = 12`, `linked_action = 0`).
* Para projeção de calendários e cálculo da data-limite a partir dos acumulados reconstruídos, o plugin reutiliza os métodos do núcleo do GLPI (`LevelAgreement::getActiveTimeBetween()` e `LevelAgreement::computeDate()`).
* Operação estritamente só de leitura (não escreve em `glpi_tickets` nem gera entradas no histórico).
* Tratamento *fail-closed*: registos malformados ou não numéricos em `glpi_logs` invalidam a linha temporal e devolvem `sem dados` em vez de serem ignorados silenciosamente.

## Funcionalidades (`v0.2.1`)

* Separador **SLA Telemetry** restrito à interface técnica (`Session::getCurrentInterface() === 'central'`) e a utilizadores com permissão de leitura no ticket (`Ticket::canViewItem()`). Utilizadores em `Self-Service` (`helpdesk`) não têm acesso.
* Motor de cálculo isolado em `src/SlaCalculator.php`, separado da camada de apresentação em `src/TicketTab.php`.
* Suporte a **SLA TTR**, **SLA TTO**, **OLA TTR** e **OLA TTO**.
* Tratamento de pausas em `Pending` e de tempo em `Solved` seguido de reabertura (alinhado com `CommonITILObject::prepareInputForUpdate()`).
* Suporte a calendários 24×7, calendários de horário útil e calendário herdado da entidade (`use_ticket_calendar = 1`).

## Matriz de validação (`GLPI 11.0.13`)

| Cenário testado | Acordo / Calendário | Pausa reconstruída vs. GLPI | Prazo GLPI | Prazo reconstruído | Diferença |
| :--- | :--- | :--- | :--- | :--- | :--- |
| Pausa em `Pending` + prazo excedido | SLA TTR 4h / `24x7` | `43 s` vs. `43 s` | `2026-12-23 02:41:13` | `2026-12-23 02:41:13` | `0 s` |
| Abertura fora de expediente + contagem em horário útil | SLA TTR 4h / `Útil 09-18` | `0 s` vs. `0 s` | `2026-12-23 13:00:00` | `2026-12-23 13:00:00` | `0 s` |
| Pausa `Pending` (`121 s`) + `Solved` com reabertura (`26 s`) | SLA TTR 4h / `Útil 09-18` | `147 s` vs. `147 s` | `2026-12-23 14:42:37` | `2026-12-23 14:42:37` | `0 s` |
| Pausa `Pending` (`121 s`) + `Solved` com reabertura (`26 s`) | OLA TTR 2h / `Útil 09-18` | `147 s` vs. `147 s` | `2026-12-23 12:42:37` | `2026-12-23 12:42:37` | `0 s` |
| TTO assumido na abertura (inalterado por pausas/reabertura) | SLA TTO 30m / `24x7` | N/A | `2026-12-23 11:10:10` | `2026-12-23 11:10:10` | `0 s` |
| Acesso com conta `Self-Service` (`helpdesk`) | Permissões | N/A | Separador oculto | Bloqueado | Validado |

## Instalação

1. Copiar ou clonar o repositório para `<glpi_root>/plugins/slatelemetry`.
2. Ativar em **Setup → Plugins → SLA Telemetry**.

## Licença

GPLv3+ — ver ficheiro `LICENSE`.
