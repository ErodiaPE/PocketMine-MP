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

namespace pocketmine\entity;

use PHPUnit\Framework\TestCase;
use pocketmine\block\Block;
use pocketmine\block\VanillaBlocks;
use pocketmine\entity\object\ItemEntity;
use pocketmine\math\AxisAlignedBB;
use pocketmine\world\format\PalettedBlockArray;
use pocketmine\world\format\SubChunk;
use pocketmine\world\World;

final class PluginOverrideTest extends TestCase{
	public function testEntityUsesOverriddenIntersectedBlocks() : void{
		$world = (new \ReflectionClass(World::class))->newInstanceWithoutConstructor();
		$water = VanillaBlocks::WATER();
		$entity = (new \ReflectionClass(CustomIntersectionEntity::class))->newInstanceWithoutConstructor();
		(new \ReflectionProperty(Entity::class, "closed"))->setValue($entity, true); //The test entity is never registered in a world.
		(new \ReflectionProperty(Entity::class, "location"))->setValue($entity, new Location(0, 64, 0, $world, 0, 0));
		$entity->boundingBox = new AxisAlignedBB(0, 64, 0, 1, 65, 1);
		$entity->intersectedBlock = $water;

		self::assertSame([$water], $entity->getBlocksAroundWithEntityInsideActions());
		self::assertSame([$water], $entity->getBlocksAroundWithEntityInsideActions());
		self::assertSame(1, $entity->intersectionQueries);
	}

	public function testReadOnlySubChunkLayersUseOverride() : void{
		$layer = new PalettedBlockArray(1);
		$section = new class($layer) extends SubChunk{
			public function __construct(private PalettedBlockArray $pluginLayer){
				parent::__construct(0, [], new PalettedBlockArray(0));
			}

			/** @phpstan-return list<PalettedBlockArray> */
			public function getBlockLayers() : array{
				return [$this->pluginLayer];
			}
		};

		self::assertSame([$layer], $section->getBlockLayersReadOnly());
	}
}

final class CustomIntersectionEntity extends ItemEntity{
	public Block $intersectedBlock;
	public int $intersectionQueries = 0;

	/** @phpstan-return \Generator<int, Block, void, void> */
	protected function getBlocksIntersected(float $inset) : \Generator{
		++$this->intersectionQueries;
		yield $this->intersectedBlock;
	}

	/** @return Block[] */
	public function getBlocksAroundWithEntityInsideActions() : array{
		return parent::getBlocksAroundWithEntityInsideActions();
	}
}
