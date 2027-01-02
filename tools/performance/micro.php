<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine Team
 * @link http://www.pocketmine.net/
 *
 *
 */

declare(strict_types=1);

use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\block\VanillaBlocks;
use pocketmine\entity\Entity;
use pocketmine\entity\object\ItemEntity;
use pocketmine\math\AxisAlignedBB;
use pocketmine\world\format\Chunk;
use pocketmine\world\World;

require ($argv[1] ?? dirname(__DIR__, 2)) . "/vendor/autoload.php";
$world = (new ReflectionClass(World::class))->newInstanceWithoutConstructor();
$chunk = new Chunk([], true);
$items = [];
for($i = 0; $i < 256; ++$i){
	$item = (new ReflectionClass(ItemEntity::class))->newInstanceWithoutConstructor();
	(new ReflectionProperty(Entity::class, "closed"))->setValue($item, true);
	$x = $i % 16;
	$z = $i >> 4;
	$item->boundingBox = new AxisAlignedBB($x, 5, $z, $x + 0.25, 5.25, $z + 0.25);
	$items[] = $item;
	$chunk->setBlockStateId($x, 4, $z, VanillaBlocks::STONE()->getStateId());
}
foreach(["minY" => -64, "maxY" => 320, "blockStateRegistry" => RuntimeBlockStateRegistry::getInstance(), "chunks" => [0 => $chunk], "entitiesByChunk" => [0 => $items]] as $name => $value){
	(new ReflectionProperty(World::class, $name))->setValue($world, $value);
}
foreach([
	"getNearbyEntities" => [$world->getNearbyEntities(...), new AxisAlignedBB(5, 5, 5, 6, 6, 6)],
	"getCollisionBlocks" => [$world->getCollisionBlocks(...), new AxisAlignedBB(5.7, 4.8, 5.7, 6.3, 5.2, 6.3)],
	"firstGroundBlock" => [static fn(AxisAlignedBB $box) => $world->getCollisionBlocks($box, true), new AxisAlignedBB(5.7, 4.8, 5.7, 6.3, 5.2, 6.3)],
	"emptySection" => [$world->getCollisionBlocks(...), new AxisAlignedBB(5.7, 36.8, 5.7, 6.3, 37.2, 6.3)],
	"getBlockCollisionBoxes" => [$world->getBlockCollisionBoxes(...), new AxisAlignedBB(5.7, 4.8, 5.7, 6.3, 6.8, 6.3)]
] as $method => [$query, $box]){
	$count = 0;
	$times = [];
	for($round = 0; $round < 8; ++$round){
		$start = hrtime(true);
		$count = 0;
		for($i = 0; $i < 10000; ++$i){
			$count += count($query($box));
		}
		if($round > 0){
			$times[] = (hrtime(true) - $start) / 1e6;
		}
	}
	sort($times);
	echo json_encode([$method, $count, $times]), PHP_EOL;
}
