# Audit de performance PocketMine-MP Erodia · 2 janvier 2027

Référence [5.53.2-erodia.9](https://github.com/ErodiaPE/PocketMine-MP/tree/f2e29b17362c49722225feb69d7ac6e537c87f46) et [code testé pour .10](https://github.com/ErodiaPE/PocketMine-MP/tree/3d7bc5120a5f495ffc2a57a6dfaa987f464f18a8). Le [banc de test](../tools/performance/README.md) et les [compteurs par essai](performance-results.json) permettent de contrôler les résultats.

## Résultats à retenir

À 32 bots, la moyenne des deux p95 de tick passe de **7,24 à 5,76 ms** (−20,5 %). Les processus consomment en moyenne 6,29 puis 4,84 secondes CPU (−23,0 %). Chaque essai envoie 12 800 entrées et 640 attaques. Les deux versions maintiennent environ 20 TPS. Les coups acceptés diffèrent, et deux essais ne suffisent pas à établir un gain général.

La mémoire reste le plus grand écart observé avec Dragonfly. Sur cette machine, le réglage automatique permet 22 workers et le chargement initial les a tous démarrés. Avec `settings.async-workers: 4` dans `pocketmine.yml`, la .10 passe de 2 283 Mio en moyenne à **601 Mio** sur un passage à 32 bots (−73,7 %). Son p95 reste à 6,11 ms. C'est une option à tester sur les mondes prégénérés. Le réglage automatique reste inchangé pour préserver la capacité de génération et les tâches asynchrones des plugins.

À 64 bots, le p95 passe de 18.57 à 13.60 ms. La .10 a traité 23 738 mouvements, 127 coups et 33 blocs cassés avec 20,00 TPS mesurés. Un seul passage par version.

À huit bots, la première mesure mixte .10 atteint 10,84 ms au p95 contre 2,85 ms sur .9. Des contrôles de développement tournaient aussi sur le poste. La reprise donne 2,735 ms sur .10 et 2,740 ms sur .9. Le CPU cumul? reste sup?rieur sur .10 dans les deux passages mixtes ? huit bots. La première mesure reste dans le tableau. La cause exacte du pic reste incertaine.

## Protocole

Windows, Intel Core i7-13700K, 24 processeurs logiques. Les clients et le serveur tournent sur la même machine. Un serveur à la fois, monde plat neuf ou copie du même monde PocketMine, survie, rayon de vue 4, réseau NetherNet local, protocole Bedrock 2259. Même générateur de charge Go pour les trois moteurs. PocketMine utilise PHP 8.5.14 et les extensions des archives Erodia, DevTools 1.17.2 et BenchProbe. PowerNukkitX 3.0.8 (f206ff9, Java 21, heap maximal 3 Gio) et [Dragonfly 0c07324](https://github.com/df-mc/dragonfly/tree/0c07324ab0b81a36fd4db54c55d3ed72ebc403cb) (Go 1.27.3) tournent sans plugin. Seul changement de lancement Dragonfly, passage explicite en survie. Hauteur des pieds adaptée au terrain de chaque moteur.

Les huit connexions sont espacées de 1 s, puis 2 s de chauffe après la dernière apparition. Chaque bot envoie 20 entrées par seconde pendant 15 s. Le temps CPU cumulé du processus serveur couvre les 15 s et 1 s de réception supplémentaire, hors démarrage et connexions. Le pic RSS est échantillonné toutes les 200 ms dans cette fenêtre. Il dépend des allocations natives, du GC, des threads, du cache et de la JVM. Aucun chiffre ne mesure le débit maximal. Les compteurs de paquets incluent la connexion.

## Déplacement seul · 8 bots

La même oscillation horizontale de 0,2 bloc est répétée dans chaque essai. Cette série fixe le nombre de commandes envoyées. La simulation interne reste propre au moteur.

| Serveur | Connexion + chauffe (s) | CPU (s) | Pic RSS (Mio) | Entrées | Attaques | Dégâts vus | Tentatives de casse | Signaux de casse |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| PocketMine .9 | 10.293 | 1.297 | 2265 | 2400 | 0 | 0 | 0 | 0 |
| PocketMine .10 | 10.258 | 1.312 | 2265 | 2400 | 0 | 0 | 0 | 0 |
| Dragonfly | 9.097 | 1.312 | 128 | 2400 | 0 | 0 | 0 | 0 |
| PowerNukkitX | 9.195 | 5.0 | 642 | 2400 | 0 | 0 | 0 | 0 |

## Déplacement, PvP et minage · 8 bots

Chaque seconde, un bot attaque le joueur visible le plus proche à trois blocs ou moins et vise un bloc de la zone commune de 5×5. Le terrain se vide. Plusieurs clients peuvent compter la même destruction. Les coups observés proviennent des événements de dégâts reçus par les victimes. Les compteurs du plugin ci-dessous donnent les événements PocketMine côté serveur. Les positions d'apparition, les entités naturelles et les validations diffèrent. On ne peut donc pas attribuer les écarts de CPU à la seule implémentation d'un moteur.

| Serveur | Connexion + chauffe (s) | CPU (s) | Pic RSS (Mio) | Entrées | Attaques | Dégâts vus | Tentatives de casse | Signaux de casse |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| PocketMine .9 | 10.321 | 1.391 | 2271 | 2400 | 120 | 40 | 117 | 28 |
| PocketMine .10 | 11.156 | 1.953 | 2277 | 2400 | 120 | 37 | 117 | 27 |
| Dragonfly | 9.083 | 1.656 | 116 | 2400 | 120 | 46 | 117 | 21 |
| PowerNukkitX | 9.183 | 8.031 | 668 | 2400 | 97 | 67 | 117 | 76 |
| .10, reprise 8 | 10.297 | 1.453 | 2266 | 2400 | 120 | 53 | 117 | 27 |
| .9, reprise 8 | 10.278 | 1.219 | 2265 | 2400 | 120 | 57 | 117 | 25 |

## Charge concentrée · PocketMine, 32 bots

Deux passages par version dans l'ordre .9, .10, .10, .9, puis un essai de réglage. Connexions espacées de 150 ms, 20 s de jeu, 1 s supplémentaire. Les mesures de chaque passage restent visibles pour apprécier la dispersion.

| Serveur | Connexion + chauffe (s) | CPU (s) | Pic RSS (Mio) | Entrées | Attaques | Dégâts vus | Tentatives de casse | Signaux de casse |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| .9 A | 7.934 | 5.656 | 2283 | 12800 | 640 | 127 | 619 | 35 |
| .10 A | 7.933 | 4.562 | 2282 | 12800 | 640 | 101 | 619 | 34 |
| .10 B | 7.929 | 5.125 | 2284 | 12800 | 640 | 113 | 619 | 34 |
| .9 B | 7.9 | 6.922 | 2283 | 12800 | 640 | 116 | 619 | 35 |
| .10, 4 workers | 7.918 | 3.859 | 601 | 12800 | 640 | 123 | 619 | 35 |
| .10, 64 | 12.769 | 10.531 | 2303 | 25600 | 1280 | 124 | 1238 | 34 |
| .9, 64 | 12.838 | 16.219 | 2241 | 25600 | 1280 | 136 | 1238 | 34 |

## Temps de tick PocketMine

Les deux premières lignes concernent le scénario mixte à huit bots. BenchProbe lit le pourcentage d'utilisation du tick précédent et le multiplie par 0,5 ms. Cette mesure plafonne à 50 ms. Les intervalles entre deux rappels utilisent une horloge monotone et incluent les attentes de l'ordonnanceur. La fenêtre va du premier au dernier mouvement avec l'effectif complet. Un léger dépassement de 20 TPS sur une fenêtre courte reflète l'arrondi et la cadence du système. Les événements sont comptés sur la session entière.

| Passage | TPS observés | p50 (ms) | p95 (ms) | p99 (ms) | Intervalle max (ms) | Intervalles >75 ms | Mouvements | Blocs | Coups |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| PocketMine .9 | 20.01 | 1.785 | 2.845 | 4.055 | 64.04 | 0 | 2320 | 20 | 40 |
| PocketMine .10 | 19.97 | 3.225 | 10.84 | 26.44 | 91.87 | 7 | 2007 | 20 | 37 |
| .10, reprise 8 | 20.0 | 1.59 | 2.735 | 3.115 | 62.49 | 0 | 2170 | 20 | 53 |
| .9, reprise 8 | 20.02 | 1.73 | 2.74 | 3.885 | 62.17 | 0 | 2114 | 20 | 57 |
| .9 A | 19.99 | 4.205 | 7.14 | 12.055 | 63.08 | 0 | 11624 | 33 | 130 |
| .10 A | 20.0 | 3.805 | 5.325 | 6.205 | 61.84 | 0 | 11807 | 33 | 103 |
| .10 B | 19.99 | 4.07 | 6.185 | 7.665 | 62.56 | 0 | 12160 | 32 | 115 |
| .9 B | 19.99 | 4.85 | 7.345 | 8.83 | 62.31 | 0 | 11752 | 33 | 119 |
| .10, 4 workers | 20.01 | 3.665 | 6.105 | 7.245 | 62.11 | 0 | 11519 | 33 | 126 |
| .10, 64 | 20.0 | 7.775 | 13.6 | 17.875 | 61.76 | 0 | 23738 | 33 | 127 |
| .9, 64 | 20.0 | 10.915 | 18.575 | 28.42 | 84.44 | 1 | 23357 | 34 | 139 |

## Mesures isolées

Médianes de 14 séries de 10 000 appels par version, en millisecondes. Deux processus par version, ordre .9, .10, .10, .9, avec une série de chauffe exclue à chaque démarrage. Même PHP 8.5.14, répertoires de sources séparés. Les totaux de résultats sont identiques.

| Méthode | .9 | .10 | Variation |
|---|---:|---:|---:|
| `getNearbyEntities` | 183.93 | 77.18 | -58.0 % |
| `getCollisionBlocks` | 133.34 | 135.88 | +1.9 % |
| `getBlockCollisionBoxes` | 46.27 | 52.93 | +14.4 % |
| `firstGroundBlock` | 60.12 | 53.15 | -11.6 % |
| `emptySection` | 123.08 | 6.30 | -94.9 % |

La dernière méthode reste inchangée et sert de témoin du bruit de mesure. Le test concentre 256 objets dans un chunk. Les gains de cette boucle ne se transposent pas directement au serveur.

## Ce qui a changé

- [Entités proches](../src/world/World.php#L3346). Chaque mise à jour des blocs voisins peut parcourir les entités des chunks adjacents. La vérification des six bornes évite un appel par candidat et conserve l'epsilon, l'ordre et l'exclusion de l'entité source. Les tests comparent les trois axes à la méthode de référence.
- [Collisions au sol](../src/world/World.php#L2204). Une requête entièrement contenue dans une section standard réutilise la section. La recherche se termine immédiatement quand elle est vide et que son bloc par défaut ne peut pas entrer en collision. Une consultation de bloc invalide la référence avant tout rappel susceptible de remplacer la section. Les chunks spécialisés conservent le chemin de lecture normal.
- [Simulation](../src/world/World.php#L1801). Un chunk sans section éligible évite une lecture des règles de jeu. Les mises à jour d'entités et le rafraîchissement des sections restent actifs. Aucune réduction du rayon de simulation ou de la fréquence des ticks.
- [Mouvement](../src/entity/Entity.php#L780). Les vecteurs standard comparent directement la distance au carré. Les sous-classes gardent leur méthode de soustraction.
- [Réseau](../src/world/World.php#L1051). Un lot de 200 mouvements ou moins évite une copie du tableau. Les groupes de 200, 201 et 401 sont testés. Pour les [petits paquets](../src/network/mcpe/StandardPacketBroadcaster.php#L82), le préfixe de longueur occupe un octet sous 128 octets. On évite alors le logarithme. Les événements, seuils de compression et destinataires restent inchangés.

## Limites et suites

Les coûts de diffusion augmentent avec le nombre de joueurs qui se voient. Les recherches d'entités dépendent de la densité locale des objets et de la fréquence des mises à jour de blocs. Le tri des chunks lors des mouvements horizontaux, les changements de rayon à chaud, les envois asynchrones et les rappels des plugins imposent de conserver l'ordre et les possibilités d'annulation. Aucun report de rappel, baisse de distance de vue par défaut ou suppression de tick n'a servi à obtenir ces résultats.

Il s'agit de tests locaux courts. Les essais ne couvrent pas les longues explorations en terrain inédit, le stockage de production, les sauvegardes pendant plusieurs heures, la latence WAN, les pauses de GC prolongées, les fermes automatisées, les explosions massives, l'ensemble des plugins Erodia ou tous les clients tiers. Les bots ne reproduisent pas toute la physique d'un client humain. Les observations ne démontrent ni une capacité maximale, ni une absence universelle de régression, ni une équivalence avec Dragonfly.

Les essais préliminaires ont révélé un seuil d'apparition trop élevé pour le rayon de test, des collisions d'identités hors ligne sur PowerNukkitX et des actions de casse refusées. Le protocole retenu utilise des identifiants synthétiques distincts et les actions intégrées à PlayerAuthInput. Les essais incomplets ont été écartés. Les avertissements sur les champs JWT supplémentaires des clients hors ligne sont restés visibles. Les entrées et les actions observées restent distinguées.

## Contrôles de livraison

- 1 166 tests PHPUnit réussis avec les extensions Erodia, JVM 21 et moteur TerraformGenerator local, sans test ignoré. PHPStan et PHP-CS-Fixer contrôlés sur les fichiers PHP modifiés. Le client Go compile et passe go vet.
- Cinnabar Terminal a rejoint PocketMine avant et après modification et atteint Gameplay. Les scénarios multijoueurs passent par gophertunnel 1.64.0. DevTools et BenchProbe écoutent les événements du serveur.
- Les archives Windows et Linux reprennent les binaires PHP de .9 après contrôle des empreintes. Le PHAR et les métadonnées ont été remplacés et relus dans les deux archives. Une première construction a été rejetée pour révision Composer obsolète, puis reconstruite avec les dépendances synchronisées. Démarrage et arrêt sous Windows et Debian en conteneur. Aucune mise en production.
