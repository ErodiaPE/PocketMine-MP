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

namespace pocketmine\block;

use pocketmine\block\tile\SculkCatalyst as TileSculkCatalyst;
use pocketmine\block\utils\BlockEventHelper;
use pocketmine\block\utils\SculkVibration;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\item\Item;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\LevelEventPacket;
use pocketmine\network\mcpe\protocol\LevelSoundEventPacket;
use pocketmine\network\mcpe\protocol\types\LevelEvent;
use pocketmine\network\mcpe\protocol\types\LevelSoundEvent;
use pocketmine\world\World;
use function count;
use function min;

final class SculkCatalyst extends Opaque{
	private const BLOOM_TICKS = 8;
	private const BLOOM_RANGE = 10;
	private const MAX_SPREAD_PER_BLOOM = 24;

	protected bool $bloom = false;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->bool($this->bloom);
	}

	public function isBloom() : bool{ return $this->bloom; }

	/** @return $this */
	public function setBloom(bool $bloom) : self{
		$this->bloom = $bloom;
		return $this;
	}

	public function getLightLevel() : int{
		return 6;
	}

	public function getDropsForCompatibleTool(Item $item) : array{
		return [];
	}

	public function isAffectedBySilkTouch() : bool{
		return true;
	}

	protected function getXpDropAmount() : int{
		return 5;
	}

	/**
	 * Uses XP from a nearby death to spread sculk. Returns the amount still available to drop.
	 */
	public static function consumeExperience(Vector3 $origin, World $world, int $experience) : int{
		$closest = null;
		$distanceSquared = self::BLOOM_RANGE ** 2;
		foreach(SculkVibration::nearbyTiles($world, $origin, self::BLOOM_RANGE, TileSculkCatalyst::class) as $tile){
			$distance = $tile->getPosition()->add(0.5, 0.5, 0.5)->distanceSquared($origin);
			if($origin->y >= $tile->getPosition()->y && ($closest === null || $distance < $distanceSquared)){
				$closest = $tile;
				$distanceSquared = $distance;
			}
		}

		$catalyst = $closest?->getBlock();
		if(!$catalyst instanceof self){
			return $experience;
		}
		$catalyst->startBloom();
		return $experience - $catalyst->spreadSculk($origin->subtract(0, 0.01, 0)->floor(), min($experience, self::MAX_SPREAD_PER_BLOOM));
	}

	private function startBloom() : void{
		$world = $this->position->getWorld();
		if(!$this->bloom){
			$this->bloom = true;
			$world->setBlock($this->position, $this);
		}
		$world->scheduleDelayedBlockUpdate($this->position, self::BLOOM_TICKS);
		$centre = $this->position->add(0.5, 0.5, 0.5);
		$world->broadcastPacketToViewers($centre, LevelEventPacket::create(LevelEvent::PARTICLE_SCULK_CATALYST_BLOOM, 0, $centre));
		$world->broadcastPacketToViewers($centre, LevelSoundEventPacket::nonActorSound(LevelSoundEvent::BLOCK_SCULK_CATALYST_BLOOM, $centre, false));
	}

	private static function canReplace(Block $block) : bool{
		return $block->hasTypeTag(BlockTypeTags::DIRT) || match($block->getTypeId()){
			BlockTypeIds::STONE, BlockTypeIds::GRANITE, BlockTypeIds::ANDESITE, BlockTypeIds::DIORITE,
			BlockTypeIds::CALCITE, BlockTypeIds::TUFF, BlockTypeIds::DEEPSLATE, BlockTypeIds::DRIPSTONE_BLOCK,
			BlockTypeIds::GRASS, BlockTypeIds::PODZOL, BlockTypeIds::MUD, BlockTypeIds::NETHERRACK, BlockTypeIds::END_STONE => true,
			default => false
		};
	}

	private function spreadSculk(Vector3 $start, int $charge) : int{
		$world = $this->position->getWorld();
		$visited = [];
		$queue = [$start];
		$converted = 0;
		for($head = 0; $head < count($queue) && $converted < $charge; ++$head){
			$position = $queue[$head];
			if(
				$position->distanceSquared($start) > 16 ||
				!$world->isInWorld($position->getFloorX(), $position->getFloorY(), $position->getFloorZ()) ||
				!$world->isInLoadedTerrain($position)
			){
				continue;
			}
			$hash = World::blockHash($position->getFloorX(), $position->getFloorY(), $position->getFloorZ());
			if(isset($visited[$hash])){
				continue;
			}
			$visited[$hash] = true;

			$block = $world->getBlock($position);
			if($block->getSide(Facing::UP)->isSolid()){
				continue;
			}
			if($block->getTypeId() !== BlockTypeIds::SCULK){
				if(!self::canReplace($block) || !BlockEventHelper::spread($block, VanillaBlocks::SCULK(), $this)){
					continue;
				}
				++$converted;
			}
			foreach(Facing::HORIZONTAL as $face){
				$queue[] = $position->getSide($face);
			}
		}
		return $converted;
	}

	public function onNearbyBlockChange() : void{
		$this->resumeUpdates();
	}

	/** @internal Resumes a bloom read from disk. */
	public function resumeUpdates() : void{
		//scheduled updates aren't saved, so this recovers a bloom interrupted by a restart
		if($this->bloom){
			$this->position->getWorld()->scheduleDelayedBlockUpdate($this->position, self::BLOOM_TICKS);
		}
	}

	public function onScheduledUpdate() : void{
		if($this->bloom){
			$this->bloom = false;
			$this->position->getWorld()->setBlock($this->position, $this);
		}
	}
}
