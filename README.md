# SLA Telemetry (GLPI 11 Plugin)

Plugin **só de leitura** (*read-only*) para o GLPI 11 que reconstrói a linha temporal de estados de um ticket a partir de `glpi_logs` e valida de forma independente as margens úteis e datas-limite de **SLA (TTR/TTO)** e **OLA (TTR/TTO)** face ao cálculo interno do GLPI.

## Requisitos

* **GLPI:** 11.0.x (validado em 11.0.13)
* **PHP:** 8.2+ (validado em 8.5.13)

## Funcionalidades (`v0.2.0`)

* Separador **SLA Telemetry** nos tickets (respeitando `Ticket::canViewItem()`).
* Motor de cálculo isolado em `src/SlaCalculator.php`, separado da vista em `src/TicketTab.php`.
* Suporte a **SLA TTR**, **SLA TTO**, **OLA TTR** e **OLA TTO** com validação ao segundo face ao GLPI.
* Reconstrução cronológica das transições de estado (`id_search_option = 12`, `linked_action = 0` em `glpi_logs`).
* Separação entre duração de relógio corrido e duração útil por calendário (`SLA TTR` e `OLA TTR`).
* Suporte a calendários 24×7, calendários de horário útil e calendário herdado da entidade (`use_ticket_calendar = 1`).
* Operação estritamente só de leitura (não escreve em `glpi_tickets` nem gera entradas no histórico).

## Instalação

1. Copiar ou clonar o repositório para `<glpi_root>/plugins/slatelemetry`.
2. Ativar em **Setup → Plugins → SLA Telemetry**.

## Licença

GPLv3+ — ver ficheiro `LICENSE`.
