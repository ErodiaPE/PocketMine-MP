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

use pocketmine\block\tile\Conduit as TileConduit;
use pocketmine\block\utils\SupportType;
use pocketmine\entity\effect\EffectInstance;
use pocketmine\entity\effect\VanillaEffects;
use pocketmine\math\AxisAlignedBB;
use pocketmine\network\mcpe\protocol\LevelSoundEventPacket;
use pocketmine\network\mcpe\protocol\types\LevelSoundEvent;
use function abs;
use function intdiv;

class ConduitBlock extends Transparent implements Waterloggable{
	private const UPDATE_TICKS = 40;
	private const EFFECT_TICKS = 260;
	private const MAX_RADIUS = 96;

	public function getLightLevel() : int{
		return 15;
	}

	protected function recalculateCollisionBoxes() : array{
		return [AxisAlignedBB::one()->contract(5 / 16, 5 / 16, 5 / 16)];
	}

	public function getSupportType(int $facing) : SupportType{
		return SupportType::NONE;
	}

	public function onNearbyBlockChange() : void{
		$this->position->getWorld()->scheduleDelayedBlockUpdate($this->position, self::UPDATE_TICKS);
	}

	public function onScheduledUpdate() : void{
		$world = $this->position->getWorld();
		$tile = $world->getTile($this->position);
		if(!$tile instanceof TileConduit){
			return;
		}

		$world->scheduleDelayedBlockUpdate($this->position, self::UPDATE_TICKS);
		$centre = $this->position->add(0.5, 0.5, 0.5);
		$players = [];
		foreach($world->getPlayers() as $player){
			if(!$player->isAlive() || $player->isSpectator()){
				continue;
			}
			$distanceSquared = $player->getPosition()->distanceSquared($centre);
			if($distanceSquared <= self::MAX_RADIUS ** 2){
				$players[] = [$player, $distanceSquared];
			}
		}
		if($players === []){
			return;
		}

		$radius = $this->getEffectRadius();
		$active = $radius !== 0;
		if($active !== $tile->isActive()){
			$tile->setActive($active);
			$event = $active ? LevelSoundEvent::CONDUIT_ACTIVATE : LevelSoundEvent::CONDUIT_DEACTIVATE;
			$world->broadcastPacketToViewers($centre, LevelSoundEventPacket::nonActorSound($event, $centre, false));
		}
		if(!$active){
			return;
		}

		foreach($players as [$player, $distanceSquared]){
			if($distanceSquared <= $radius ** 2 &&
				(self::isWaterBlock($world->getBlock($player->getPosition())) || $player->isUnderwater())){
				$player->getEffects()->add(new EffectInstance(VanillaEffects::CONDUIT_POWER(), self::EFFECT_TICKS, ambient: true));
			}
		}
	}

	private static function isWaterBlock(Block $block) : bool{
		return $block->getWater() !== null || $block instanceof Kelp || $block instanceof Seagrass || $block instanceof BubbleColumn;
	}

	private function getEffectRadius() : int{
		$world = $this->position->getWorld();
		$x = $this->position->getFloorX();
		$y = $this->position->getFloorY();
		$z = $this->position->getFloorZ();
		if(!$world->isInWorld($x, $y - 1, $z) || !$world->isInWorld($x, $y + 1, $z)){
			return 0;
		}

		// Bedrock checks all 26 neighbours. The conduit itself can be dry.
		for($dx = -1; $dx <= 1; ++$dx){
			for($dy = -1; $dy <= 1; ++$dy){
				for($dz = -1; $dz <= 1; ++$dz){
					if(($dx !== 0 || $dy !== 0 || $dz !== 0) && !self::isWaterBlock($world->getBlockAt($x + $dx, $y + $dy, $z + $dz))){
						return 0;
					}
				}
			}
		}

		$count = 0;
		for($dx = -2; $dx <= 2; ++$dx){
			for($dy = -2; $dy <= 2; ++$dy){
				for($dz = -2; $dz <= 2; ++$dz){
					//Only count the perimeter of each of the three centre planes, once per position.
					if(
						($dx === 0 && (abs($dy) === 2 || abs($dz) === 2)) ||
						($dy === 0 && (abs($dx) === 2 || abs($dz) === 2)) ||
						($dz === 0 && (abs($dx) === 2 || abs($dy) === 2))
					){
						$count += match($world->getBlockAt($x + $dx, $y + $dy, $z + $dz)->getTypeId()){
							BlockTypeIds::PRISMARINE, BlockTypeIds::DARK_PRISMARINE, BlockTypeIds::PRISMARINE_BRICKS, BlockTypeIds::SEA_LANTERN => 1,
							default => 0
						};
					}
				}
			}
		}
		return $count >= 16 ? 16 * intdiv($count, 7) : 0;
	}
}
