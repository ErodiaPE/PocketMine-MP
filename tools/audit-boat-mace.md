# Sièges et smash sur Bedrock 1.26.70.3

## Méthode

Des joueurs simulés ont été placés sur un sol plat à Y=160 dans un monde de test du serveur officiel Bedrock 1.26.70.3. Les mesures portent sur quatre variantes de bateau, la rotation, les effets de la masse à plusieurs distances et la présence d’un mur. Le laboratoire publie `EntityRideableComponent.getSeats()`, `Entity.location`, `Entity.getRotation()` et la vitesse au tick suivant le coup. [API GameTest](https://learn.microsoft.com/en-us/minecraft/creator/scriptapi/minecraft/server-gametest/simulatedplayer?view=minecraft-bedrock-experimental) · [API Seat](https://learn.microsoft.com/en-us/minecraft/creator/scriptapi/minecraft/server/seat?view=minecraft-bedrock-stable)

## Bateaux

| Variante | X local en solo | X locaux à deux | Y local du siège | Y des pieds par rapport à la position monde du bateau |
|---|---:|---|---:|---:|
| Bateau en chêne | 0 | +0,2 / −0,6 | −0,2 | −0,225 |
| Radeau en bambou | 0 | +0,2 / −0,6 | +0,1 | +0,075 |
| Bateau en chêne avec coffre | +0,2 | — | −0,2 | −0,225 |
| Radeau en bambou avec coffre | +0,2 | — | +0,1 | +0,075 |

Au yaw 90°, les offsets de siège X +0,2 et −0,6 deviennent respectivement Z +0,2 et −0,6. La limite déclarée par chaque siège était de 90°. Pour les sièges dont l’orientation dépend de la famille de l’entité, `getSeats()` renvoie une valeur statique de 0° et les définitions du comportement donnent −90° pour la famille joueur. La rotation renvoyée par les joueurs simulés dépendait de l’occupation et du temps écoulé après la rotation. La caméra et la pose d’un vrai client restent à vérifier. [Bateau vanilla](https://learn.microsoft.com/en-us/minecraft/creator/reference/source/vanillabehaviorpack_snippets/entities/boat?view=minecraft-bedrock-stable) · [Bateau avec coffre vanilla](https://learn.microsoft.com/en-us/minecraft/creator/reference/source/vanillabehaviorpack_snippets/entities/chest_boat?view=minecraft-bedrock-stable) · [Composant du radeau](https://wiki.bedrock.dev/entities/vanilla-usage-components.html)

`Boat.php` applique maintenant l’offset mesuré aux pieds et utilise les coordonnées locales du siège pour ses métadonnées. L’offset de coque de 0,375 reste employé pour les paquets de position et les corrections de prédiction. Une interaction de montée ou de descente peut marquer `causedByRider`. Une promotion, une expulsion serveur ou la transmission du lien à un nouvel observateur ont leur propre sémantique. Les tests existants couvrent le flottement, la séparation entre prédiction de conduite et déplacement à pied, la sauvegarde de la variante sans passager et la capacité du coffre. Le nouveau test couvre les quatre variantes, les positions après promotion et la transmission du lien lorsque les deux acteurs sont visibles. La prise en charge actuelle concerne les joueurs. L’embarquement des créatures et les angles d’une caméra de jeu restent hors de cette validation.

## Masse

| Mesure BDS | Résultat |
|---|---|
| Smash réussi sans Wind Burst | La vitesse verticale du joueur retombe à zéro et sa distance de chute est réinitialisée |
| Cible secondaire au sol à 0,25 / 1,25 / 2,25 blocs dans l’axe | Impulsion horizontale de 1,35 / 0,75 / 0,15 et déplacement vertical initial d’environ 0,5216 |
| Cible secondaire au sol à 2,5 / 2,75 / 3 blocs dans l’axe | Impulsion horizontale de 0 / −0,15 / −0,30 si la boîte de l’entité entre dans la zone, avec le même déplacement vertical |
| Smash léger puis lourd | Même poussée secondaire pour les distances de chute testées de 2,11 et 6,59 blocs |
| Wind Burst I / II / III | Vitesse verticale du joueur de 1,10 / 1,63 / 2,06. Les niveaux I et II ont remonté de 7,02 et 14,04 blocs. Le niveau III a atteint la limite haute dégagée du laboratoire avant la hauteur attendue de 21 blocs |
| Wind Burst hors de la zone du smash | Impulsion additionnelle centrée aux pieds du joueur. Les mesures en terrain ouvert concordent avec une atténuation par la distance sur 6 blocs, une direction vers les yeux de l’entité et une force égale à la vitesse de lancement |

Le test avec un mur plein bloque la poussée Wind Burst. L’implémentation vérifie un rayon vers les yeux de l’entité. L’exposition partielle derrière une forme ou un coin, les résistances et la fidélité des interactions de la rafale avec les blocs n’ont pas été mesurées. Wind Burst réinitialise la chute précédente. Il ne pose aucune protection de charge de vent pour la retombée qui suit. [Journal officiel de Bedrock 1.21](https://www.minecraft.net/en-us/article/minecraft-1-21-bedrock-changelog) · [Masse](https://minecraft.wiki/w/Mace) · [Wind Burst](https://minecraft.wiki/w/Wind_Burst)

Le son conserve le choix des événements Bedrock `mace.smash_air`, `mace.smash_ground` et `mace.heavy_smash_ground`. Le serveur émet l’événement de poussière 9815 quand la cible est au sol et que le centre de ses pieds est au-dessus d’une collision de bloc. Le protocole public identifie 9815 comme `AddParticleSmashAttackGroundDust`. L’usage de la position de l’impact et de la valeur 0 est également présent dans `PowerNukkitX/src/main/java/org/powernukkitx/item/ItemMace.java` dans la version consultée. Wind Burst emploie la particule de rafale déjà utilisée par la charge de vent. [Table des événements Bedrock](https://prismarinejs.github.io/minecraft-data/protocol/bedrock/1.21.124/)

Les tests vérifient que les sons et la poussière passent par la diffusion de `World`, sérialisent et relisent les paquets, et contrôlent les vecteurs des deux poussées. Le rendu de la poussière, les sons perçus, les paquets du serveur de référence et le rendu des sièges dans un client Bedrock réel restent à vérifier.

## Vérification

Depuis `PocketMine-MP`, `php -d zend.assertions=1 vendor/bin/phpunit --bootstrap vendor/autoload.php --filter 'BoatRidingTest|ChestBoatTest|MaceTest|CombatDamageTest' tests/phpunit` a réussi avec 54 tests et 582 assertions.
