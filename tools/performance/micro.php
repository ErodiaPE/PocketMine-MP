<?php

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
	"getNearbyEntities" => new AxisAlignedBB(5, 5, 5, 6, 6, 6),
	"getCollisionBlocks" => new AxisAlignedBB(5.7, 4.8, 5.7, 6.3, 5.2, 6.3),
	"getBlockCollisionBoxes" => new AxisAlignedBB(5.7, 4.8, 5.7, 6.3, 6.8, 6.3)
] as $method => $box){
	$times = [];
	for($round = 0; $round < 8; ++$round){
		$start = hrtime(true);
		$count = 0;
		for($i = 0; $i < 10000; ++$i){
			$count += count($world->$method($box));
		}
		if($round > 0){
			$times[] = (hrtime(true) - $start) / 1e6;
		}
	}
	sort($times);
	echo json_encode([$method, $count, $times]), PHP_EOL;
}
