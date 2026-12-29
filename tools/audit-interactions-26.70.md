# Canne, cartes, seaux et boules de glace sur Bedrock 1.26.70.3

Les essais utilisent un [joueur simulé de GameTest](https://learn.microsoft.com/en-us/minecraft/creator/scriptapi/minecraft/server-gametest/simulatedplayer?view=minecraft-bedrock-experimental) sur le serveur officiel Bedrock 1.26.70.3. Les résultats décrivent les actions du serveur. Aucun client graphique ne participait aux essais.

## Canne à pêche

Sur 36 ticks, le joueur a tenté une utilisation par tick. Les appels dans l’air ont réussi aux ticks 0, 10, 20 et 30, avec respectivement 1, 0, 1 et 0 hameçon dans le monde. Les appels isolés de `useItemInSlotOnBlock` sur la pierre ont renvoyé un succès aux mêmes ticks, sans faire apparaître d’hameçon. Le test mixte a également respecté le même intervalle. Une carte vide, une boule de neige et une boule de glace ont donné le même rythme dans l’air. Ces observations ne permettent pas d’attribuer un délai propre à la canne au client Bedrock.

PocketMine accepte déjà un lancer depuis le clic bloc. Pour préserver ce comportement, le gestionnaire réseau retient la première utilisation réussie et applique un délai de 10 ticks par type d’objet pour la canne et les cartes vides. Une interaction bloc suivie d’une utilisation dans l’air ne peut donc plus remonter immédiatement une ligne qui vient de partir. Les plugins qui appellent directement les méthodes des objets gardent leur fonctionnement.

Le [test des deux chemins réseau](../tests/phpunit/player/OffHandTest.php) vérifie que le même hameçon reste actif pendant les neuf ticks suivants et que la remontée fonctionne au dixième. Les [tests de pêche](../tests/phpunit/item/FishingRodTest.php) couvrent aussi le changement de main ou d’emplacement, les annulations, les prises et les enchantements. La distribution exacte du butin et les intervalles des clics physiques restent à mesurer.

## Cartes et répétitions en créatif

Sur Bedrock, une carte vide seule devient une carte remplie en main. Une pile de quatre donne trois cartes vides et une carte remplie. La lecture des données sauvegardées a montré un identifiant long `map_uuid`, des indices `map_name_index` successifs et le marqueur `map_display_players` à 1 sur la carte de localisation uniquement.

PocketMine conservait la carte vide en créatif et ajoutait une carte à chaque utilisation. La conversion consomme désormais une unité et les répétitions automatiques de simulation sont ignorées pour les cartes vides. Le premier paquet peut déjà montrer le chunk du joueur. Le balayage couvre ensuite les 8×8 chunks de la carte au niveau zéro, dans un rayon de 128 blocs. Seuls les chunks chargés et peuplés sont lus, avec un budget partagé de 16 échantillons par tick.

Les [tests des cartes](../tests/phpunit/world/map/MapDataTest.php) vérifient le premier paquet, une mise à jour de coin, les couleurs, la persistance, le marqueur, la possession et la limite de requêtes. La palette reste simplifiée. La table de cartographie et les marqueurs des autres joueurs restent à traiter.

## Seaux et boules de glace

Le seau de morue a placé de l’eau sur Bedrock. Le seau de cube de soufre est sec. Sur Erodia, les six seaux aquatiques déposent volontairement uniquement l’eau. Les [tests de la couche d’eau](../tests/phpunit/world/WaterloggingTest.php) couvrent les seaux aquatiques, la pose accroupie et l’inventaire créatif. Le seau de cube de soufre ne pose pas d’eau.

La [boule de glace de Bedrock 26.70](https://www.minecraft.net/en-us/article/minecraft--bedrock-edition-26-70-changelog) était enregistrée comme simple objet. Le projectile utilise une vitesse initiale de 1,5, une traînée de 0,01 et une gravité de 0,03. Les essais à vitesse contrôlée ont donné 1 point de dégâts à 0,25 et 0,5, 2 points à 0,8, 1, 1,3 et 1,5, puis 3 points à 2. La formule retenue arrondit vers le haut les dégâts de base multipliés par le rapport entre vitesse d’impact et vitesse de lancement. Les tests vérifient aussi le lancement en main secondaire et l’annulation par un plugin. Le rendu de l’impact et le son restent à vérifier en jeu.
