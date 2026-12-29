<div align="center">

<img src="Public/img/icon.svg" alt="" width="96">

# MetaWhatsApp

Responeu els clients de WhatsApp Business des del FreeScout

[![Darrera versió](https://img.shields.io/github/v/release/losimo/freescout-meta-whatsapp)](https://github.com/losimo/freescout-meta-whatsapp/releases/latest) [![Llicència](https://img.shields.io/github/license/losimo/freescout-meta-whatsapp)](LICENSE) [![Versió del FreeScout](https://img.shields.io/badge/FreeScout-1.8.234%2B-0078D7)](docs/ca/setup.md#compatibilitat-amb-freescout) [![Versió de PHP](https://img.shields.io/badge/PHP-7.1%2B-777BB4)](docs/ca/setup.md#compatibilitat-amb-freescout)

[Català](README.ca.md) · [English](README.md) · [Castellano](README.es.md) · [Nederlands](README.nl.md) · [Slovenčina](README.sk.md)

**[Inici ràpid](#inici-ràpid) · [Funcions](#funcions) · [Límits](#límits) · [Resolució de problemes](docs/ca/troubleshooting.md) · [Seguretat](SECURITY.ca.md) · [Versions](https://github.com/losimo/freescout-meta-whatsapp/releases)**

</div>

El mòdul connecta el FreeScout **directament amb la Cloud API de Meta**, amb el vostre compte de Meta i sense cap intermediari de pagament. Quan un missatge no es pot entregar, diu el motiu a l'agent.

<a href="docs/ca/conversation-view.png"><img src="docs/ca/conversation-view.png" alt="Una conversa de WhatsApp al FreeScout, tal com la veu un agent"></a>

> [!NOTE]
> **Comproveu que el vostre compte de WhatsApp Business tingui un mètode de pagament donat d'alta.** Fonts del sector diuen que els comptes que no en tinguin deixen de tenir els missatges de servei entregats, en comptes de rebre'n la factura després. No surt a cap pàgina de Meta, aquest mòdul no ho pot comprovar per vosaltres, i la fallada és silenciosa: els clients continuen escrivint i les respostes deixen d'arribar. Vegeu [Què cobra Meta](docs/ca/daily-use.md#què-cobra-meta).

<!-- Revisar quan Meta publiqui la franquícia, o deixi de contradir-se entre la
     pàgina de tarifes i el changelog. El novembre del 2026 el changelog encara
     diu que les converses de servei són gratis des del novembre del 2024. -->

> **Última versió: 3.11.0.** La finestra de 24 hores ara té en compte els missatges del client en totes les converses amb el mateix número. Vegeu les [versions](https://github.com/losimo/freescout-meta-whatsapp/releases) i el [registre de canvis](CHANGELOG.md) complet, en anglès.

## Inici ràpid

**Què us cal:** FreeScout 1.8.234 o posterior (provat fins a la 1.8.256), PHP 7.1 o posterior, una adreça HTTPS pública, el cron del FreeScout en marxa i un número de telèfon per a WhatsApp. Més detall sobre les [versions](docs/ca/setup.md#compatibilitat-amb-freescout).

> **Ja feu servir el número a l'aplicació WhatsApp o WhatsApp Business?** Primer heu d'eliminar aquell compte a l'aplicació, i **se'n perdrà l'historial de converses**. Feu-ne una còpia de seguretat o utilitzeu un altre número. [Què cal saber abans](docs/ca/setup.md#requisits-previs-a-meta).

1. **Instal·leu el mòdul.** Baixeu el zip de la [pàgina de versions](https://github.com/losimo/freescout-meta-whatsapp/releases), descomprimiu-lo a `Modules/MetaWhatsApp` i activeu-lo a **Gestiona → Mòduls**. [Instal·lació](docs/ca/setup.md#installació)
2. **Prepareu Meta.** Creeu una App de tipus Business amb el producte WhatsApp, [registreu el número de telèfon](docs/ca/setup.md#registra-el-numero) i obteniu el Phone Number ID, l'ID del compte de missatgeria (Meta encara l'anomena **WABA ID**), un token d'accés permanent i l'App Secret. [Requisits previs](docs/ca/setup.md#requisits-previs-a-meta)
3. **Afegiu el canal.** A **Gestiona → WhatsApp → Afegeix compte**, enganxeu aquests quatre valors i deseu. [A FreeScout](docs/ca/setup.md#a-freescout)
4. **Connecteu el webhook.** Copieu a Meta l'URL del webhook i el token de verificació de la pàgina del compte, i activeu el camp `messages`. [A Meta](docs/ca/setup.md#a-meta)
5. **Proveu-ho.** Escriviu al número des d'un telèfon, responeu des del FreeScout i comproveu que la resposta arriba.

Si el pas 5 no funciona, aneu a [Resolució de problemes](docs/ca/troubleshooting.md). Abans de fer-lo servir amb clients, repasseu la [llista per passar a producció](docs/ca/setup.md#checklist-per-passar-a-compte-real).

## Funcions

| Àrea | Què fa |
|---|---|
| **Missatges** | Rep text, imatges, vídeo, àudio, documents, adhesius, ubicacions, contactes i reaccions. Envia text i fitxers. El que no pot mostrar arriba com a "Missatge no compatible", i així ningú no passa per alt que el client ha escrit. |
| **Finestra de 24 hores** | Un compte enrere en directe a la conversa. Quan la finestra es tanca, un avís ofereix una plantilla aprovada. [Més informació](docs/ca/daily-use.md#finestra-de-24-hores) |
| **Plantilles** | Fins a 5 de fixes per compte, o un selector amb les plantilles que Meta ha aprovat, amb les seves variables. Sempre les envia un agent. |
| **Missatges fallits** | L'agent rep una nota amb el motiu i la conversa es reobre. Els errors que ha d'arreglar un administrador també poden arribar per correu. |
| **Diversos números** | Cada número és un canal propi, i les respostes surten del canal de la bústia de la conversa. |
| **Clients** | S'identifiquen pel telèfon o per l'ID de WhatsApp, mai pel nom del perfil. Si algú canvia de número, el mòdul ho segueix. [Més informació](docs/ca/daily-use.md#a-qui-satribueix-el-missatge) |
| **Salut del compte** | Prova de connexió, última activitat, últim error i un registre opcional del que Meta comunica sobre el compte. |
| **Dades personals** | Una pantalla per trobar i eliminar el que el mòdul guarda d'una persona, amb comprovant. [Què es guarda i on](docs/personal-data.md) (en anglès) |
| **Seguretat** | Es rebutgen les crides al webhook sense una signatura vàlida de Meta. Les credencials es guarden xifrades. |
| **FreeScout** | No es modifica cap fitxer del nucli, i les bústies de correu funcionen com sempre. En català, anglès, castellà, neerlandès i eslovac. |

La [matriu de capacitats](docs/capability-matrix.md) té el detall de cada tipus, en anglès.

## Captures de pantalla

<table>
<tr>
<td width="50%" valign="top"><a href="docs/ca/accounts-list.png"><img src="docs/ca/accounts-list.png" alt="Llistat de comptes WhatsApp"></a><br><sub>Llistat de canals WhatsApp configurats</sub></td>
<td width="50%" valign="top"><a href="docs/ca/add-channel.png"><img src="docs/ca/add-channel.png" alt="Formulari d&#x27;alta del canal"></a><br><sub>Alta d'un canal nou (formulari channel-first)</sub></td>
</tr>
<tr>
<td width="50%" valign="top"><a href="docs/ca/account-health.png"><img src="docs/ca/account-health.png" alt="Panell de salut del compte"></a><br><sub>Salut del compte, amb els botons de prova de connexió i subscripció del webhook, i el darrer error que Meta ha comunicat per al número mateix</sub></td>
<td width="50%" valign="top"><a href="docs/ca/detailed-log.png"><img src="docs/ca/detailed-log.png" alt="Panell del registre detallat"></a><br><sub>Ajustos del mòdul: el registre detallat que s'encén durant una finestra i es conserva uns dies, si es registren els errors que ha d'arreglar un administrador, si els registres d'auditoria desen els identificadors dels clients, i de qui venen les notes automàtiques</sub></td>
</tr>
<tr>
<td width="50%" valign="top"><a href="docs/ca/expired-window-banner.png"><img src="docs/ca/expired-window-banner.png" alt="Avís de finestra caducada"></a><br><sub>Avís a la conversa quan la finestra de 24 hores del client sembla caducada</sub></td>
<td width="50%" valign="top"><a href="docs/ca/erasure-screen.png"><img src="docs/ca/erasure-screen.png" alt="Pantalla de dret de supressió"></a><br><sub>Atenent una petició de dret de supressió: el que el mòdul guarda d'una persona, abans de decidir eliminar-ho</sub></td>
</tr>
<tr>
<td width="50%" valign="top"><a href="docs/ca/template-picker.png"><img src="docs/ca/template-picker.png" alt="Selector de plantilles"></a><br><sub>El selector de plantilles: cada camp amb el nom que li dona Meta i el seu exemple com a pista, i una plantilla que encara no pot enviar, amb el motiu</sub></td>
<td width="50%"></td>
</tr>
</table>

## Límits

- **El client escriu primer.** Un agent encara no pot començar una conversa de WhatsApp des del FreeScout.
- **Fora de la finestra de 24 hores, només plantilles.** És la norma de Meta, i també val per als fitxers.
- **Les plantilles amb una imatge, un vídeo, un document o una ubicació a la capçalera** encara no es poden enviar.
- **Marketing Messages API:** no us hi doneu d'alta encara, perquè el mòdul no hi envia. [Per què](docs/ca/setup.md#a-meta)
- **Els números, en un sol portafolis empresarial.** No s'admeten números de diversos portafolis de Meta. [Per què](docs/ca/setup.md#requisits-previs-a-meta)

[Totes les limitacions conegudes](docs/ca/daily-use.md#limitacions-conegudes)

El que no fem expressament: chatbots, campanyes massives i automatitzacions, ni connectar-nos amb el protocol no oficial del WhatsApp Web. Aquest protocol està fet per enginyeria inversa i pot acabar amb el número suspès, cosa que en una línia d'atenció atura totes les converses de cop.

## Directament amb Meta o amb un intermediari

Hi ha dues maneres de connectar un servei d'atenció amb WhatsApp. Aquest mòdul fa servir la primera. L'altra us pot anar millor si preferiu que algú us ajudi amb la part de Meta.

| | Directament amb Meta (aquest mòdul) | Amb un intermediari |
|---|---|---|
| **Què pagueu** | Les tarifes de Meta. El mòdul és gratuït i no cobra cap comissió | Les tarifes de Meta més la quota de l'intermediari, per mes o per missatge¹ |
| **Per on passen els missatges** | Entre Meta i el vostre FreeScout | També passen per l'intermediari |
| **Compte i accés** | El vostre compte de Meta i el vostre token d'accés | Doneu accés al vostre compte a l'intermediari, o en feu servir un que us facilita² |
| **Posada en marxa** | Creeu l'App de Meta, el token i el webhook, amb la nostra [guia](docs/ca/setup.md) | Normalment més senzilla, amb el suport de l'intermediari² |
| **Mantenir el número a l'aplicació WhatsApp Business** | No és possible | Possible amb alguns socis de Meta³ |

<sub>Comprovat el 27 de desembre del 2026. ¹ Per exemple, [Twilio](https://www.twilio.com/en-us/whatsapp/pricing) cobra 0,005 $ per missatge, rebut o enviat, i [1msg.io](https://1msg.io/), 39 $ per canal al mes. ² Segons la mateixa pàgina de 1msg.io i la [guia d'alta de Twilio](https://www.twilio.com/docs/whatsapp/self-sign-up). ³ [Pàgina de Meta sobre el trasllat d'un número](https://developers.facebook.com/documentation/business-messaging/whatsapp/solution-providers/migrate-existing-whatsapp-number-to-a-business-account).</sub>

**Si necessiteu una altra cosa**, aquests projectes de codi obert també fan servir l'API oficial de Meta:

- [wacrm](https://github.com/ArnasDon/wacrm): un CRM de WhatsApp, per a embuts de venda, campanyes i automatitzacions.
- [libredesk](https://github.com/abhinavxd/libredesk): un servei d'atenció amb WhatsApp, per a equips que no fan servir el FreeScout.

## Documentació

- [Configuració](docs/ca/setup.md): instal·lació, Meta, el canal, la llista per passar a producció i la compatibilitat
- [Ús diari](docs/ca/daily-use.md): com s'identifiquen els clients, la finestra de 24 hores, què cobra Meta, fitxers i plantilles
- [Resolució de problemes](docs/ca/troubleshooting.md): símptomes, registres i [quan no és cosa del mòdul](docs/ca/troubleshooting.md#quan-no-és-cosa-del-mòdul)
- En anglès: [dades personals](docs/personal-data.md) · [matriu de capacitats](docs/capability-matrix.md) · [registre de canvis](CHANGELOG.md)

## Comunitat

Les preguntes, els errors i les idees són benvinguts a les [issues](https://github.com/losimo/freescout-meta-whatsapp/issues). Per participar-hi, vegeu la [guia de contribució](CONTRIBUTING.ca.md) i el [codi de conducta](docs/conduct.ca.md). Per informar d'una vulnerabilitat en privat, vegeu la [política de seguretat](SECURITY.ca.md).

## Tests

La suite de tests del mòdul es pot executar amb:

```bash
vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php Modules/MetaWhatsApp/Tests
```

Els tests treballen contra la base de dades de la instal·lació amb rollback per test i no deixen dades persistents.

## Llicència

AGPL-3.0, igual que FreeScout.

## Marques

WhatsApp i Meta són marques de Meta Platforms, Inc. Aquest mòdul és un projecte
independent, no hi està afiliat ni compta amb el seu suport, i fa servir
aquests noms només per dir a quin servei es connecta.

## Credits

L'auricular de la icona del mòdul és de Font Awesome Free 6.7.2, de
Fonticons, Inc., amb llicència [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/).
L'hem recolorat de blanc i posat damunt d'un camp blau de FreeScout.
