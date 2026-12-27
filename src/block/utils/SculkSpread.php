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

namespace pocketmine\block\utils;

use pocketmine\block\Block;
use pocketmine\block\BlockTypeIds;
use pocketmine\block\BlockTypeTags;
use pocketmine\block\SculkCatalyst;
use pocketmine\block\SculkVein;
use pocketmine\block\VanillaBlocks;
use pocketmine\block\Water;
use pocketmine\event\block\BlockSpreadEvent;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\world\World;
use function count;

final class SculkSpread{
	private const RADIUS_SQUARED = 16;
	private const MAX_CELLS = 96;

	/** @return int XP spent on accepted block changes */
	public static function spread(World $world, Vector3 $start, SculkCatalyst $catalyst, int $charge) : int{
		$startBlock = self::getLoadedBlock($world, $start);
		if($startBlock === null){
			return 0;
		}
		//A death against the ground may be rounded into its topmost block.
		if($startBlock->isSolid()){
			$start = $start->getSide(Facing::UP);
		}

		$queue = [$start];
		$visited = [World::blockHash($start->getFloorX(), $start->getFloorY(), $start->getFloorZ()) => true];
		$spent = 0;
		for($head = 0; $head < count($queue) && $spent < $charge; ++$head){
			$position = $queue[$head];
			$cell = self::getLoadedBlock($world, $position);
			if($cell === null || !self::canHostVein($cell)){
				continue;
			}

			$faces = $cell instanceof SculkVein ? $cell->getFaces() : Facing::ALL;
			$naturalFaces = [];
			$touchesSculk = false;
			foreach($faces as $face){
				$support = self::getSupport($world, $position, $face);
				if($support === null){
					continue;
				}
				if($support->getTypeId() === BlockTypeIds::SCULK){
					$touchesSculk = true;
				}elseif(self::canConvert($support)){
					$naturalFaces[] = $face;
				}
			}

			if($head === 0 && !$cell instanceof SculkVein && !$touchesSculk && $naturalFaces !== []){
				//Seed exposed terrain directly where the entity died.
				$face = $naturalFaces[0];
				$support = self::getSupport($world, $position, $face);
				if($support !== null && self::applySpread($world, $support, VanillaBlocks::SCULK(), $catalyst)){
					++$spent;
					$touchesSculk = self::getLoadedBlock($world, $position->getSide($face))?->getTypeId() === BlockTypeIds::SCULK;
				}
			}elseif($cell instanceof SculkVein || $naturalFaces !== []){
				if(!$cell instanceof SculkVein &&
					self::applySpread($world, $cell, VanillaBlocks::SCULK_VEIN()->setFaces($naturalFaces), $catalyst)){
					++$spent;
					$cell = self::getLoadedBlock($world, $position);
				}

				if($cell instanceof SculkVein){
					$touchesSculk = $touchesSculk || $naturalFaces !== [];
					foreach($naturalFaces as $face){
						if($spent >= $charge){
							break;
						}
						$current = self::getLoadedBlock($world, $position);
						$support = self::getSupport($world, $position, $face);
						if($current instanceof SculkVein && $current->hasFace($face) &&
							$support !== null && self::canConvert($support) &&
							self::applySpread($world, $support, VanillaBlocks::SCULK(), $current)){
							++$spent;
						}
					}
				}
			}

			if(!$touchesSculk){
				continue;
			}
			foreach(Facing::ALL as $face){
				if(count($queue) >= self::MAX_CELLS){
					break;
				}
				$next = $position->getSide($face);
				if($next->distanceSquared($start) > self::RADIUS_SQUARED ||
					!$world->isInWorld($next->getFloorX(), $next->getFloorY(), $next->getFloorZ())){
					continue;
				}
				$hash = World::blockHash($next->getFloorX(), $next->getFloorY(), $next->getFloorZ());
				if(!isset($visited[$hash])){
					$visited[$hash] = true;
					$queue[] = $next;
				}
			}
		}
		return $spent;
	}

	private static function canHostVein(Block $block) : bool{
		return $block instanceof SculkVein || $block->getTypeId() === BlockTypeIds::AIR ||
			($block instanceof Water && $block->isSource());
	}

	private static function canConvert(Block $block) : bool{
		return $block->hasTypeTag(BlockTypeTags::DIRT) || match($block->getTypeId()){
			BlockTypeIds::STONE, BlockTypeIds::GRANITE, BlockTypeIds::ANDESITE, BlockTypeIds::DIORITE,
			BlockTypeIds::CALCITE, BlockTypeIds::TUFF, BlockTypeIds::DEEPSLATE, BlockTypeIds::DRIPSTONE_BLOCK,
			BlockTypeIds::GRASS, BlockTypeIds::PODZOL, BlockTypeIds::MUD, BlockTypeIds::NETHERRACK, BlockTypeIds::END_STONE,
			BlockTypeIds::CLAY, BlockTypeIds::GRAVEL, BlockTypeIds::SAND, BlockTypeIds::SOUL_SAND, BlockTypeIds::SOUL_SOIL,
			BlockTypeIds::MOSS_BLOCK => true,
			default => false
		};
	}

	private static function getSupport(World $world, Vector3 $position, int $face) : ?Block{
		$support = self::getLoadedBlock($world, $position->getSide($face));
		return $support?->getSupportType(Facing::opposite($face)) === SupportType::FULL ? $support : null;
	}

	private static function getLoadedBlock(World $world, Vector3 $position) : ?Block{
		return $world->isInWorld($position->getFloorX(), $position->getFloorY(), $position->getFloorZ()) &&
			$world->isInLoadedTerrain($position) ? $world->getBlock($position) : null;
	}

	private static function applySpread(World $world, Block $old, Block $new, Block $source) : bool{
		$position = $old->getPosition();
		$oldStateId = $old->getStateId();
		if(BlockSpreadEvent::hasHandlers()){
			$sourcePosition = $source->getPosition();
			$sourceStateId = $source->getStateId();
			$event = new BlockSpreadEvent($old, $source, $new);
			$event->call();
			if($event->isCancelled() || self::getLoadedBlock($world, $sourcePosition)?->getStateId() !== $sourceStateId){
				return false;
			}
			$new = $event->getNewState();
		}
		if(self::getLoadedBlock($world, $position)?->getStateId() !== $oldStateId ||
			$new->getStateId() === $oldStateId){
			return false;
		}
		if($new instanceof SculkVein){
			$faces = $new->getFaces();
			if($faces === []){
				return false;
			}
			foreach($faces as $face){
				if(self::getSupport($world, $position, $face) === null){
					return false;
				}
			}
		}
		$world->setBlock($position, $new);
		return true;
	}
}
