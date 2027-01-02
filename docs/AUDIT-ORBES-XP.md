# Orbes d’expérience en farm

Audit du 2 janvier 2027 sur ErodiaPE/PocketMine-MP 5.53.2-erodia.8, base `641d0c5`. Les fichiers World, ExperienceOrb et ExperienceManager de cette révision correspondent à ceux du PHAR de test avant modification.

## Origine de la charge

Les morts de mobs et de joueurs, le minage, la pêche, les bouteilles vanilla et la meule passent par `World::dropExperience()`. Le service de spawners d’Engine choisit en amont si le kill donne de l’XP. La modification conserve ce calcul. Le RegionListener d’Engine continue de désactiver l’attraction dans les zones sans ramassage et les doubles de l’animation de mort restent exclus. Les crédits directs, notamment ceux de BottleXP, ne créent pas d’orbes.

Le découpage standard de 5 points produit trois entités de valeurs 3, 1 et 1. Chaque entité a son mouvement, sa recherche de cible, ses mises à jour réseau et son affichage. La première recherche avait lieu au 21e tick. Le délai entre deux ramassages était de deux ticks.

## Réglages et limites

- Dans `src/world/World.php`, un drop de 1 à 50 points tient dans une orbe. Pour les gros montants, les grandes valeurs vanilla restent utilisées jusqu’au reliquat de 50 points ou moins. Les méthodes publiques de découpage vanilla restent disponibles.
- Le monde mémorise au plus huit identifiants récents. Un drop peut rejoindre une orbe à 1,5 bloc ou moins, pendant ses dix premiers ticks, tant qu’elle reste sans cible et que le total tient dans 50 points. La fusion ne réinitialise pas sa durée de vie. Aucune recherche dans tous les chunks n’est ajoutée pour fusionner.
- Une orbe ciblée, morte, retirée ou ayant une durée de vie personnalisée est exclue. Les orbes déjà dispersées ne sont pas regroupées rétroactivement. Deux joueurs proches peuvent se partager différemment les gains, car une même orbe va à une personne.
- `World::dropExperience()` renvoie les orbes affectées, qui peuvent déjà exister. Les plugins qui additionnent les valeurs des retours de plusieurs appels doivent compter le montant demandé pour chaque drop afin de ne pas recompter la même orbe.
- Dans `src/entity/object/ExperienceOrb.php`, première recherche au deuxième tick, puis toutes les 20 ticks sans cible. Portée conservée à huit blocs et ramassage au contact. L’accélération passe de 0,20 à 0,28 avec la même courbe. Un spectateur ou un PNJ sans attraction ne masque plus un joueur éligible.
- Dans `src/entity/ExperienceManager.php`, un seul tick de délai après ramassage. Raccommodage traite plusieurs objets si nécessaire, avec le coût existant et un seul crédit du reliquat. La distribution des réparations entre objets peut changer.

## Mesures reproductibles

| Scénario | Avant | Après | Valeur émise |
|---|---:|---:|---:|
| Un drop isolé de 5 XP | 3 orbes | 1 orbe | 5 XP |
| 100 drops de 5 XP au même point dans le même tick | 300 orbes | 10 orbes | 500 XP |

Le nombre initial est calculé avec le découpage d’origine. Le second scénario a été vérifié en comptant les identifiants distincts et les valeurs finales sur un serveur PocketMine isolé avec Engine et l’addon Érodia. Le gain de 96,7 % concerne uniquement le nombre d’entités créées dans cette rafale. Il ne mesure ni les FPS ni le temps de tick en jeu.

Les tests ciblés se lancent avec `php vendor/bin/phpunit tests/phpunit/entity/ExperienceOrbTest.php tests/phpunit/entity/MendingTest.php`. La suite complète se lance avec `php vendor/bin/phpunit tests/phpunit`. Les tests couvrent notamment les valeurs limites, le NBT, la conservation de l’XP, le contact, le double ramassage, les cibles inéligibles, la fusion et les réparations. La suite du 2 janvier a exécuté 1 139 tests sans échec, avec 21 tests ignorés sur 1 160. Le PHAR doit être chargé au démarrage de PocketMine. Un rechargement d’Engine ne remplace pas le moteur.
