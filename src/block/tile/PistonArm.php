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

namespace pocketmine\block\tile;

use pocketmine\math\Vector3;
use pocketmine\nbt\NBT;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\network\mcpe\protocol\BlockActorDataPacket;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\world\format\Chunk;
use pocketmine\world\World;

class PistonArm extends Spawnable{
	use PreservedSpawnDataTrait;

	private const TAG_STICKY = "Sticky";
	private const PRESERVED_TAGS = [
		"Progress", "LastProgress", "State", "NewState", self::TAG_STICKY, "isMovable", "AttachedBlocks", "BreakBlocks"
	];

	private ?bool $pendingExtension = null;

	public function __construct(World $world, Vector3 $pos){
		parent::__construct($world, $pos);
		//retracted piston at rest
		$this->preserved = CompoundTag::create()
			->setFloat("Progress", 0.0)
			->setFloat("LastProgress", 0.0)
			->setByte("State", 0)
			->setByte("NewState", 0)
			->setByte(self::TAG_STICKY, 0)
			->setByte("isMovable", 1)
			->setTag("AttachedBlocks", new ListTag([], NBT::TAG_Int))
			->setTag("BreakBlocks", new ListTag([], NBT::TAG_Int));
	}

	public function setSticky(bool $sticky) : void{
		($this->preserved ??= new CompoundTag())->setByte(self::TAG_STICKY, $sticky ? 1 : 0);
		$this->clearSpawnCompoundCache();
	}

	public function setPendingExtension(?bool $extension) : void{
		$this->pendingExtension = $extension;
	}

	public function takePendingExtension() : ?bool{
		$extension = $this->pendingExtension;
		$this->pendingExtension = null;
		return $extension;
	}

	public function setExtended(bool $extended) : void{
		($this->preserved ??= new CompoundTag())
			->setFloat("Progress", $extended ? 1.0 : 0.0)
			->setFloat("LastProgress", $extended ? 1.0 : 0.0)
			->setByte("State", $extended ? 2 : 0)
			->setByte("NewState", $extended ? 2 : 0)
			->setByte("isMovable", $extended ? 0 : 1)
			->setTag("AttachedBlocks", new ListTag([], NBT::TAG_Int))
			->setTag("BreakBlocks", new ListTag([], NBT::TAG_Int));
		$this->clearSpawnCompoundCache();

		$world = $this->position->getWorld();
		$world->getChunk($this->position->getFloorX() >> Chunk::COORD_BIT_SIZE, $this->position->getFloorZ() >> Chunk::COORD_BIT_SIZE)
			?->setTerrainDirtyFlag(Chunk::DIRTY_FLAG_BLOCKS, true);
		$world->broadcastPacketToViewers($this->position, BlockActorDataPacket::create(
			BlockPosition::fromVector3($this->position),
			$this->getSerializedSpawnCompound()
		));
	}
}
