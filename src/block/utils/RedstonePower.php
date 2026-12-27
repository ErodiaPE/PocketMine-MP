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

/**
 * All Block classes are in here
 */
namespace pocketmine\block\utils;

use pocketmine\block\Block;
use pocketmine\block\BlockTypeIds;
use pocketmine\block\Button;
use pocketmine\block\CalibratedSculkSensor;
use pocketmine\block\DetectorRail;
use pocketmine\block\Door;
use pocketmine\block\FenceGate;
use pocketmine\block\Lectern;
use pocketmine\block\Lever;
use pocketmine\block\Observer;
use pocketmine\block\Piston;
use pocketmine\block\PressurePlate;
use pocketmine\block\Redstone;
use pocketmine\block\RedstoneComparator;
use pocketmine\block\RedstoneRepeater;
use pocketmine\block\RedstoneTorch;
use pocketmine\block\RedstoneWire;
use pocketmine\block\SimplePressurePlate;
use pocketmine\block\tile\Chest;
use pocketmine\block\Trapdoor;
use pocketmine\block\TrappedChest;
use pocketmine\block\TripwireHook;
use pocketmine\math\Axis;
use pocketmine\math\Facing;
use pocketmine\world\sound\DoorSound;
use function count;
use function max;
use function min;

/**
 * Queries read neighbouring states only. Wires and repeaters publish their own output on block updates,
 * so a circuit can contain loops without recursively traversing the network.
 */
final class RedstonePower{

	private function __construct(){}

	public static function isConductor(Block $block) : bool{
		return !$block->isTransparent() && !$block instanceof Observer && !$block instanceof Piston && $block->isFullCube();
	}

	/** $face points out of the source, towards the receiving block. */
	public static function getOutput(Block $source, int $face, bool $strongOnly = false) : int{
		if(!$source instanceof RedstoneSignalEmitter){
			return 0;
		}
		if($source instanceof CalibratedSculkSensor && $source->getFacing() === Facing::opposite($face)){
			return 0;
		}
		if($source instanceof RedstoneWire){
			if($face === Facing::UP || ($face !== Facing::DOWN && $source->getConnection($face) === RedstoneWireConnectionType::NONE)){
				return 0;
			}
			return $source->getOutputSignalStrength();
		}
		if($source instanceof RedstoneRepeater || $source instanceof RedstoneComparator || $source instanceof Observer){
			if(!$source->isPowered() || $face !== Facing::opposite($source->getFacing())){
				return 0;
			}
			return $source instanceof RedstoneComparator ? $source->getOutputSignalStrength() : 15;
		}
		if($source instanceof RedstoneTorch){
			return $source->isLit() && $face !== Facing::opposite($source->getFacing()) && (!$strongOnly || $face === Facing::UP) ? 15 : 0;
		}
		if($strongOnly){
			$support = match(true){
				$source instanceof Button, $source instanceof TripwireHook => Facing::opposite($source->getFacing()),
				$source instanceof Lever => Facing::opposite($source->getFacing()->getFacing()),
				$source instanceof PressurePlate, $source instanceof DetectorRail, $source instanceof Lectern, $source instanceof TrappedChest => Facing::DOWN,
				default => null
			};
			if($face !== $support){
				return 0;
			}
		}

		if($source instanceof TrappedChest){
			$pos = $source->getPosition();
			$tile = $pos->getWorld()->getTile($pos);
			return $tile instanceof Chest ? min(15, count($tile->getInventory()->getViewers())) : 0;
		}
		if($source instanceof AnalogRedstoneSignalEmitter){
			return $source->getOutputSignalStrength();
		}
		$on = match(true){
			$source instanceof Redstone => true,
			$source instanceof Button, $source instanceof SimplePressurePlate => $source->isPressed(),
			$source instanceof Lever, $source instanceof DetectorRail => $source->isActivated(),
			$source instanceof TripwireHook => $source->isPowered(),
			$source instanceof Lectern => $source->isProducingSignal(),
			default => false
		};
		return $on ? 15 : 0;
	}

	/** $face points out of the receiver, towards the source. */
	public static function getInputFrom(Block $receiver, int $face) : int{
		$source = $receiver->getSide($face);
		$wire = $receiver instanceof RedstoneWire;
		if($wire && $source instanceof RedstoneWire){
			return Facing::axis($face) === Axis::Y ? 0 : max(0, $source->getOutputSignalStrength() - 1);
		}

		$output = self::getOutput($source, Facing::opposite($face));
		if($output < 15 && self::isConductor($source)){
			// A solid cube conducts at most one hop. Weakly powered cubes can't feed dust back into itself.
			$output = max($output, self::getConductedPower($source, $wire, Facing::opposite($face)));
		}
		return $output;
	}

	public static function getConductedPower(Block $conductor, bool $ignoreDust = false, ?int $exceptFace = null) : int{
		$power = 0;
		foreach(Facing::ALL as $side){
			if($side === $exceptFace){
				continue;
			}
			$source = $conductor->getSide($side);
			if($ignoreDust && $source instanceof RedstoneWire){
				continue;
			}
			$power = max($power, self::getOutput($source, Facing::opposite($side), true));
			if($power === 15){
				break;
			}
		}
		return $power;
	}

	public static function getInput(Block $receiver, ?int $exceptFace = null) : int{
		$power = 0;
		foreach(Facing::ALL as $face){
			if($face === $exceptFace){
				continue;
			}
			$power = max($power, self::getInputFrom($receiver, $face));
			if($power === 15){
				break;
			}
		}
		return $power;
	}

	/** @internal Opening an unpowered wooden door by hand should not trigger an immediate close. */
	public static function updateOpenable(Door|Trapdoor|FenceGate $block, bool $signalChanged) : void{
		$iron = $block->getTypeId() === BlockTypeIds::IRON_DOOR || $block->getTypeId() === BlockTypeIds::IRON_TRAPDOOR;
		if(!$signalChanged && !$iron && $block->isOpen()){
			return;
		}
		$affected = $block->getAffectedBlocks();
		$powered = false;
		foreach($affected as $part){
			if(self::getInput($part) > 0){
				$powered = true;
				break;
			}
		}
		if($powered !== $block->isOpen()){
			$pos = $block->getPosition();
			$world = $pos->getWorld();
			foreach($affected as $part){
				if($part instanceof Door || $part instanceof Trapdoor || $part instanceof FenceGate){
					$world->setBlock($part->getPosition(), $part->setOpen($powered));
				}
			}
			$world->addSound($pos, new DoorSound());
		}
	}
}
