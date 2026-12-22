# Pacote Google Play

Artes geradas com imagegen seguindo as versões aprovadas. Botijão dourado nas ilustrações externas; capturas reais preservadas integralmente, inclusive a identidade e os produtos atualmente exibidos pelo app. Não foram substituídos assets do projeto. Sem commit ou push.

Envio: **Play Console → Presença na loja → Listagem principal**.

| Arquivo | Destino |
| --- | --- |
| gasemcasa/play/icon-512.png | Ícone do app cliente |
| gasemcasa/play/feature-graphic.png | Recurso gráfico do cliente |
| gasemcasa/play/phone-01.png | Captura: catálogo |
| gasemcasa/play/phone-02.png | Captura: telefone |
| gasemcasa/play/phone-03.png | Captura: carrinho |
| gasemcasa/play/phone-04.png | Captura: acompanhamento no mapa |
| gasemcasa/play/phone-05.png | Captura: histórico |
| gasemcasa/play/phone-06.png | Captura: revenda e ajuda |
| entregador/play/icon-512.png | Ícone do entregador |
| entregador/play/feature-graphic.png | Recurso gráfico do entregador |
| entregador/play/phone-01.png | Captura: início |
| entregador/play/phone-02.png | Captura: iniciar jornada |
| entregador/play/phone-03.png | Captura: fila |
| entregador/play/phone-04.png | Captura: detalhes da entrega |
| entregador/play/phone-05.png | Captura: acesso |

`textos.md` de cada app contém a listagem. `validacao-play.md` registra dimensões, alfa e tamanho de todos os arquivos finais. `preview-play.png` é uma visão geral, não enviar à loja. `sources/` guarda as artes aprovadas e a correspondência entre capturas e títulos. `build_play.py` recompõe e valida o pacote com Python e Pillow; usa as fontes Sora do repositório e as artes originais no cache de geração.

São cinco capturas distintas do entregador porque há cinco telas reais fornecidas. Não há captura real de comprovante com foto ou pagamento por PIX/cartão aberto; nenhuma tela foi inventada. As marcas de atribuição dos mapas nas capturas reais foram preservadas.

Este pacote é para Google Play. Capturas Apple e ícones adaptativos/notificações não estão incluídos nesta entrega.

## ⚠ Revisão antes do envio (PIE P2-B-09/10, agente C2, 21/11)

Não enviar à loja sem resolver:

| Arquivo | Problema |
| --- | --- |
| `gasemcasa/play/phone-02.png` (e `raw/02-login-telefone.png`, de onde sai) | Mostra nome e sobrenome e um celular com DDD 42 em formato válido. Pode ser pessoa real (cliente ou colaborador). Refazer com dado fictício, p. ex. "Maria Exemplo" / (42) 90000-0000. |
| `gasemcasa/raw/11-perfil.png` | Mesmo nome e celular no card do Perfil. Não está no pacote da Play, mas não deve ser reaproveitada. Também não mostra a linha nova "Privacidade e termos". |
| `gasemcasa/raw/03-codigo-sms.png`, `raw/04-endereco-no-mapa.png` | Não conferidas uma a uma: podem trazer o mesmo telefone ou um endereço real. Conferir antes de usar. |
| `gasemcasa/play/phone-02.png`, `feature-graphic.png` | Marca "Dubena" na tela de entrada. No marketplace o app é da plataforma; a marca muda junto com o nome comercial. |
| `gasemcasa/textos.md` | Revisado: sem "cartão no app", com a escolha de revenda (existe no marketplace). |

As capturas não foram regeradas (fora do escopo): precisam de um build com dado fictício.
