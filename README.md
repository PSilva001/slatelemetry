# SLA Telemetry (GLPI 11 Plugin)

Plugin **só de leitura** (*read-only*) para o GLPI 11 que reconstrói a linha temporal de estados de um ticket a partir de `glpi_logs` e valida de forma independente a margem útil e a data-limite TTR face ao cálculo interno do GLPI.

## Requisitos

* **GLPI:** 11.0.x (validado em 11.0.13)
* **PHP:** 8.2+ (validado em 8.5.13)

## Funcionalidades (`v0.1.0`)

* Separador **SLA Telemetry** nos tickets (respeitando `Ticket::canViewItem()`).
* Reconstrução cronológica das transições de estado (`id_search_option = 12`, `linked_action = 0` em `glpi_logs`).
* Separação entre duração de relógio corrido e duração útil segundo o calendário do SLA.
* Suporte a calendários 24×7, calendários de horário útil e calendário herdado da entidade (`use_ticket_calendar = 1`).
* Cálculo independente da margem útil e da data-limite TTR, com comparação ao segundo face a `time_to_resolve`.
* Operação estritamente só de leitura (não escreve em `glpi_tickets` nem gera entradas no histórico).

## Fora de âmbito nesta versão

* Telemetria de **TTO** e **OLA**.
* Validação em produção de `use_ticket_calendar = 1` com múltiplos níveis de subentidades.
* Extração do motor de cálculo para uma classe dedicada (`SlaCalculator`) separada da apresentação.

## Instalação

1. Copiar ou clonar o repositório para `<glpi_root>/plugins/slatelemetry`.
2. Ativar em **Setup → Plugins → SLA Telemetry**.

## Licença

GPLv3+ — ver ficheiro `LICENSE`.
