# Croissance des pousses sur Bedrock 1.26.70.3

## Protocole

Sur le serveur officiel Bedrock 1.26.70.3, dans un monde plat à Y=160, un joueur simulé en survie a appliqué la poudre d’os sur les pousses via `useItemInSlotOnBlock`. Les scripts ont désactivé les ticks aléatoires, observé le nombre d’items dans l’inventaire et compté les blocs couche par couche après chaque croissance. Pour les arbres 2×2, le joueur a interagi avec le coin sud-est. Deux séries de croissance ont été complétées par une série avec obstacles. Les définitions locales `definitions/features` ont servi à vérifier les formes classiques et les plages de hauteur de référence. [API GameTest](https://learn.microsoft.com/en-us/minecraft/creator/scriptapi/minecraft/server-gametest/simulatedplayer?view=minecraft-bedrock-experimental) · [Paramètres Bedrock d’une structure d’arbre](https://learn.microsoft.com/en-us/minecraft/creator/reference/content/featuresreference/examples/features/minecraft_tree_feature)

## Silhouettes

Les comptages sont les valeurs observées sur les arbres effectivement poussés dans les deux séries. L’implémentation génère ses propres structures à partir de ces observations et des paramètres de référence.

| Pousse | Observation sur Bedrock | Forme dans PocketMine-MP |
|---|---|---|
| Chêne | 4 à 6 bûches et 54 à 56 feuilles sur les petites variantes observées. Lianes possibles. La définition vanilla documente un tirage de 1 sur 10 pour la variante branchue. | Tronc simple de 4 à 7 bûches sous quatre couches de feuilles. Variante branchue avec cimes arrondies. Repli sur la variante branchue si le chêne ordinaire échoue à cause du volume disponible. |
| Bouleau | Tronc droit de 5 ou 6 bûches et environ 55 feuilles dans l’échantillon. | Tronc droit de 5 à 8 bûches et cime sur quatre niveaux. La variante de forêt ancienne reste réservée à la génération de terrain. |
| Épicéa simple | Une petite pousse de 4 bûches et 5 feuilles, puis deux épicéas de 6 et 7 bûches avec 58 à 59 feuilles. Lianes sur un arbre. | Couronne étagée ou petite couronne en pointe selon le tirage, avec des lianes occasionnelles sur le tronc. La petite forme extrême observée reste à caractériser. |
| Épicéa 2×2 | 57 à 105 bûches, 303 à 335 feuilles et podzol au pied. | Tronc 2×2, couronne étagée ou couronne courte du méga-pin, et plaques de podzol autour de la souche. |
| Acajou simple | 6 à 10 bûches en colonne et 54 à 55 feuilles. | Tronc de 4 à 11 bûches et cime classique. Les lianes occasionnelles suivent la variante documentée. |
| Acajou 2×2 | 63 à 113 bûches, 266 à 304 feuilles, branches hautes et lianes. | Tronc 2×2, branches ascendantes à l’axe horizontal, calotte plus large que les branches et lianes fixées au tronc. |
| Acacia | 8 à 11 bûches et 57 à 80 feuilles, avec une seconde branche variable. | Tronc oblique, branche latérale et plateaux feuillus à deux niveaux. Le choix de direction dépend de la graine du générateur. |
| Chêne noir 2×2 | 35 à 49 bûches et 114 à 127 feuilles sur une couronne basse et large. | Base 2×2, tronc pouvant dévier, branches courtes et couronne étagée de type toit. |
| Chêne pâle 2×2 | 35 à 48 bûches et 113 à 122 feuilles, sans mousse suspendue ni cœur de grinceur dans les trois spécimens issus de pousses. | Architecture de chêne noir avec les blocs du chêne pâle. Les décorations de la génération naturelle du jardin pâle sont distinctes de la croissance d’une pousse. |
| Cerisier | 9 à 23 bûches et 127 à 351 feuilles, avec des silhouettes compactes ou plusieurs étages de grandes branches. | Une à trois branches inclinées, des bûches correctement orientées et une couronne étalée avec des feuilles pendantes. |
| Peuplier | 10 à 18 bûches, 183 à 290 feuilles et un à deux polypores dans les arbres échantillonnés. Feuillage rouge et jaune observé. | Tronc droit, ramifications latérales, couronne fuselée et polypores orientés vers l’extérieur du tronc. Le sélecteur conserve aussi le feuillage orange. |
| Palétuvier | 15 à 26 bûches, 249 à 450 feuilles, 32 à 48 racines, des lianes, des propagules suspendues et des tapis de mousse. La première bûche est à 5 à 7 blocs au-dessus du sol. | Tronc surélevé, racines aériennes divergentes pouvant toucher la boue, cime ramifiée, lianes, propagules et tapis de mousse. Les racines peuvent passer dans l’eau et conserver les sources via la gestion d’eau du monde. |
| Azalée et azalée fleurie | 5 à 6 bûches de chêne, 49 à 68 feuilles mixtes. Le bloc de sol devient une terre racineuse. | Un tronc bas avec déport cardinal et une cime mêlant les deux types de feuilles sur une seule terre racineuse. |
| Pousse de bambou | L’engrais produit deux blocs de bambou, dont un portant des feuilles. | Même transition, soumise à une case libre. Le bambou déjà poussé limite aussi chaque allongement à l’espace réellement libre. |

[Pousses et espace de croissance](https://minecraft.wiki/w/Sapling) · [Épicéas et podzol](https://minecraft.wiki/w/Spruce) · [Arbres à lianes](https://minecraft.wiki/w/Tree_with_Vines) · [Azalée](https://minecraft.wiki/w/Azalea_tree) · [Palétuvier](https://minecraft.wiki/w/Mangrove_Propagule) · [Peuplier](https://minecraft.wiki/w/Poplar) · [Bambou](https://minecraft.wiki/w/Bamboo)

## Engrais, support et obstacles

- Les pousses ordinaires passent d’abord par l’état prêt. Sur Bedrock, un essai peut consommer la poudre d’os sans avancer le stade. Un chêne déjà prêt sous plafond consomme aussi l’item, sans toucher au plafond. Le chêne noir isolé testé conserve l’item et reste à son stade initial. Le chêne pâle partage cette règle des quatre pousses.
- La croissance 2×2 démarre depuis le coin nord-ouest du carré détecté. La vérification contrôle les quatre supports et les dégagements de l’essence. Un épicéa ou un acajou groupé dont le grand arbre est bloqué reste en pousse. Une bûche existante coupe le passage, même si son type correspond à l’arbre. Une transaction rejetée ne pose aucune partie du tronc.
- Les azalées et les propagules plantées peuvent avancer directement vers l’arbre après un essai réussi. Une propagule suspendue mûrit sur place. Les applications bloquées par la pierre sur ces plantes et sur les pousses de bambou conservent l’item. Les transactions de croissance sont toujours soumises aux événements PocketMine-MP.
- Les pousses ordinaires, le bambou, les azalées et les propagules reconnaissent les blocs de mousse comme support. Les azalées et les propagules acceptent aussi l’argile.

[Poudre d’os](https://minecraft.wiki/w/Bone_meal) · [Croissance sous l’eau et supports des propagules](https://minecraft.wiki/w/Mangrove_Propagule)

## Vérification et limites

La suite `tests/phpunit/world/generator/object` exerce `onInteract()` avec un monde contrôlé et des tirages reproductibles. Elle couvre toutes les pousses, les quatre coins du carré, un carré incomplet ou mixte, les plafonds, le sol en pierre, les bûches préexistantes, la phase prête et la consommation de poudre d’os. Des assertions de forme contrôlent les branches et les volumes de feuilles, le podzol et les racines.

Les relevés portent sur quelques structures de chaque essence. Les fréquences de variantes, le détail de chaque feuille, la densité de lianes des palétuviers, les motifs de podzol et le traitement des obstacles périphériques restent des approximations. Les ruches et leurs abeilles, les arbres tombés et les décorations propres à la génération naturelle n’ont pas été validés. La passe de tests vérifie le serveur et les états de blocs. Le rendu dans un client PocketMine-MP et l’eau des palétuviers en situation réelle restent à vérifier.
