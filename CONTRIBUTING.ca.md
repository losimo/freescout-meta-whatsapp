# Guia de contribució

[Català](CONTRIBUTING.ca.md) · [English](CONTRIBUTING.md) · [Castellano](CONTRIBUTING.es.md) · [Slovenčina](CONTRIBUTING.sk.md)

MetaWhatsApp és un projecte obert amb manteniment responsable. La bona fe és el punt de partida, però l'obertura no vol dir acceptar qualsevol canvi sense criteri. El projecte té una arquitectura definida, un abast de MVP clar i unes línies vermelles que cal respectar.

## Filosofia

Volem contribucions útils, ben argumentades i fàcilment mantenibles. Els canvis petits i evidents són benvinguts; els canvis que afecten arquitectura, seguretat, UX del core o abast funcional s'han de parlar abans.

La pitjor experiència per a tothom és una PR gran i treballada que s'ha de rebutjar després per una decisió que es podia aclarir en una issue.

## Abans de començar

Tria el canal correcte:

| Tens... | Fes... |
|---|---|
| Un bug reproduïble | Obre una issue de bug. |
| Una pregunta d'ús | Obre una issue de pregunta. |
| Una proposta de canvi o funcionalitat | Obre una issue de proposta. |
| Una vulnerabilitat | Mai una issue pública; usa el canal privat de seguretat. |

Per a bugs petits i evidents, una PR directa és benvinguda. Per a qualsevol altra cosa que pugui tocar arquitectura, seguretat, UX del core o abast, obre una issue abans de treballar la PR.

## Què és benvingut

- Correccions de bugs amb test de regressió.
- Millores de documentació i traduccions.
- Tests addicionals per a comportament existent.
- Millores d'UX dins de l'abast actual.
- Compatibilitat amb noves versions de FreeScout, si no altera el model del mòdul.

## Què requereix discussió prèvia

Requereixen discussió prèvia obligatòria:

- Funcionalitats noves, encara que siguin petites.
- Canvis a l'esquema de base de dades.
- Dependències noves.
- Refactors que toquin més d'un component.
- Qualsevol canvi als camins sensibles descrits més avall.

## Línies vermelles

Aquestes no són negociables per PR directa:

1. Zero-core: no es modifica el core de FreeScout.
2. No es relaxa la seguretat per simplificar la UX.
3. El model fail-closed del webhook no es trenca.
4. No s'afegeix funcionalitat fora del MVP sense acord previ.
5. No s'introdueixen dependències o abstraccions prematures sense una justificació forta.

## Canvis sensibles

Aquests àmbits requereixen discussió prèvia sempre, encara que la modificació sembli petita:

- El webhook i la verificació HMAC.
- El maneig de credencials i secrets.
- Els jobs i la cua.
- Qualsevol punt que depengui de la semàntica del core de FreeScout, com hooks, finestra d'undo, tipus de conversa o `customer_channel`.

Les PR directes sobre aquests camins sense issue vinculada es poden tancar sense fusió. No és desconfiança; és que en aquests punts els errors no sempre es veuen al diff, sinó en producció.

## Requisits mínims d'una PR

Qualsevol PR hauria d'incloure:

- Descripció clara del canvi.
- Motivació.
- Impacte funcional.
- Impacte de seguretat, si escau.
- Tests que cobreixin el canvi, o una justificació explícita si no n'hi ha.
- Documentació actualitzada, si cal.
- Codi coherent amb l'estil existent.

Si el canvi altera alguna limitació o expectativa documentada, la documentació també s'ha d'actualitzar.

## Idioma

**L'anglès és l'idioma de treball d'aquest codi**: missatges de commit, comentaris, noms dels tests, logs i discussió als issues. Només es tradueix el text visible per l'usuari, que viu a `Resources/lang/` (anglès, català, castellà, neerlandès i eslovac) i mai va escrit dins el codi.

**El vostre idioma hi és benvingut, i no cal que escriviu PHP.** El FreeScout porta una pantalla de traducció integrada, i llegeix també els mòduls de la comunitat: aneu a Gestionar » Traduir, premeu Importar traduccions, trieu el grup MetaWhatsApp i traduïu des del navegador. La [guia pas a pas](https://github.com/freescout-help-desk/freescout/wiki/Translate) del mateix FreeScout ho explica. Feu-nos arribar el resultat com us vagi millor, per un issue, una pull request o un correu, i sortirà a la versió següent.

Les cadenes noves arriben primer en anglès, i un idioma que encara no les tingui ensenya l'anglès a la pantalla, mai la clau crua. Per tant una traducció mai no bloqueja ni queda trencada, només menys completa del que podria ser.

**Qui manté cada idioma.** L'anglès, el català, el castellà i l'eslovac els mantenen els autors del mòdul; l'eslovac, amb la revisió d'[@MarkoD](https://github.com/MarkoD). El neerlandès el manté [@jeroenedig](https://github.com/jeroenedig). No escrivim traduccions d'un idioma que manté una altra persona, ni una sola cadena encara que estiguem dins del fitxer: qui el parla decideix com es llegeix. Si t'encarregues d'un idioma, el teu nom surt aquí.

El codi anterior porta comentaris i noms de test en català, d'abans que el projecte tingués col·laboradors de fora. Es van substituint a mesura que es toquen els fitxers, no de cop, així que durant un temps hi conviuran tots dos. El codi nou ha de ser en anglès.

## Política de discussions

Separa sempre aquests casos:

- Bug.
- Pregunta.
- Proposta.
- Vulnerabilitat.

Això ajuda a mantenir les converses ordenades i fa més ràpida la presa de decisions.

## To de manteniment

Les revisions es faran de manera clara, franca i orientada a producte. Les propostes s'acceptaran per impacte, no per volum de feina. Els desacords es poden discutir, però cal aportar arguments nous i concrets.

## Números de versió

Aquest mòdul segueix el [versionat semàntic](https://semver.org): el primer número canvia quan alguna cosa de la qual depeneu deixa de funcionar com ho feia, el segon quan s'afegeix funcionalitat sense trencar el que ja hi havia, el tercer per a correccions compatibles.

El semver deixa marge al mig, i la pregunta que fem servir per decidir-ho és què li diu el número a qui està valorant si actualitza: *si actualitzo, què em passa?* El que no es nota va al tercer, el que es veurà o es comportarà diferent va al segon, i el que pot fer desaparèixer alguna cosa de la qual depeneu va al primer. Una correcció es pot guanyar el segon número així. Si una errada feia sortir a la pantalla un nom equivocat, treure-la és una correcció, i tot i així en notareu la diferència.

## Tests

La suite es pot executar amb:

```bash
vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php Modules/MetaWhatsApp/Tests
```

Els tests treballen contra la base de dades de la instal·lació amb rollback per test i no deixen dades persistents.

### Les guardes

Gairebé tota la suite prova comportament. Un fitxer no: `Tests/RegressionGuardsTest.php` llegeix el codi font del mòdul i falla quan es trenca una regla sobre la seva forma. Hi ha una regla per cada cosa que algú ens ha reportat, i gairebé totes diuen el mateix de maneres diferents: que un sol lloc decideix una cosa i tots els altres li ho pregunten. La mateixa comprovació de sortida va estar copiada a tres jobs i es va arreglar job a job, que és per què va tornar reportada quatre vegades (#18, #25, #28, #29).

Si una falla a la teva PR, no és una queixa d'estil. El docblock que té a sobre diu quin report va pagar la regla. Si la regla és equivocada, digues-ho a la PR i la canviem o la retirem; el que no toca és rebaixar l'asserció fins que passi.

Les que és més probable que trobis:

- una crida nova a cURL: cap `curl_close()` enlloc del mòdul (#69);
- un job de sortida nou: delega la comprovació de compte, la de via de contacte, el maneig de fallides i el buidatge de notificacions en lloc de portar-ne una còpia pròpia;
- una nota a una conversa: l'escriu `Support/ConversationNote` i no ho fa ningú més (#43, #55);
- una negativa a lliurar: es registra a nivell error i no a warning, perquè sobrevisqui a un `log_level` per damunt de warning (#18);
- text visible per l'usuari, traduccions incloses: cap guió llarg (#20).

Dues regles més es comproven en un fitxer que no publiquem, perquè la teva feina no pot trencar cap de les dues: text en català que arriba al registre, que és una llista de paraules catalanes, i una taula de dates de retirada de la Graph API, que caduca amb el calendari i no amb el canvi de ningú.

## Nota final

Si tens dubtes sobre si una idea encaixa en el MVP, si toca una ruta sensible o si pot tenir implicacions de seguretat, obre una issue abans de programar.
