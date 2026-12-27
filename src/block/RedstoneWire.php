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

use pocketmine\block\utils\AnalogRedstoneSignalEmitter;
use pocketmine\block\utils\AnalogRedstoneSignalEmitterTrait;
use pocketmine\block\utils\RedstonePower;
use pocketmine\block\utils\RedstoneSignalEmitter;
use pocketmine\block\utils\RedstoneWireConnectionType;
use pocketmine\block\utils\StaticSupportTrait;
use pocketmine\block\utils\SupportType;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\math\Axis;
use pocketmine\math\Facing;
use pocketmine\utils\AssumptionFailedError;
use function intdiv;
use function max;

class RedstoneWire extends Flowable implements AnalogRedstoneSignalEmitter{
	use AnalogRedstoneSignalEmitterTrait;
	use StaticSupportTrait;

	/**
	 * @var RedstoneWireConnectionType[]
	 * @phpstan-var array<int, RedstoneWireConnectionType>
	 */
	protected array $connections = [];

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->boundedIntAuto(0, 15, $this->signalStrength);

		//borrowed from RuntimeDataWriter::wallConnections
		$packed = 0;
		foreach(Facing::HORIZONTAL as $offset => $facing){
			$packed += match($this->getConnection($facing)){
				RedstoneWireConnectionType::NONE => 0,
				RedstoneWireConnectionType::SIDE => 1,
				RedstoneWireConnectionType::UP => 2,
			} * (3 ** $offset);
		}
		$w->boundedIntAuto(0, (3 ** 4) - 1, $packed);
		foreach(Facing::HORIZONTAL as $offset => $facing){
			$this->connections[$facing] = match(intdiv($packed, 3 ** $offset) % 3){
				0 => RedstoneWireConnectionType::NONE,
				1 => RedstoneWireConnectionType::SIDE,
				2 => RedstoneWireConnectionType::UP,
				default => throw new AssumptionFailedError("Unreachable")
			};
		}
	}

	/**
	 * @param int $facing one of Facing::NORTH/EAST/SOUTH/WEST
	 */
	public function getConnection(int $facing) : RedstoneWireConnectionType{
		return $this->connections[$facing] ?? RedstoneWireConnectionType::NONE;
	}

	/**
	 * @param int $facing one of Facing::NORTH/EAST/SOUTH/WEST
	 * @return $this
	 */
	public function setConnection(int $facing, RedstoneWireConnectionType $type) : self{
		$axis = Facing::axis($facing);
		if($axis !== Axis::X && $axis !== Axis::Z){
			throw new \InvalidArgumentException("Facing must be horizontal");
		}
		$this->connections[$facing] = $type;
		return $this;
	}

	public function onNearbyBlockChange() : void{
		if(!$this->canBeSupportedAt($this)){
			$this->position->getWorld()->useBreakOn($this->position);
			return;
		}
		$changed = $this->recalculateConnections();
		$power = RedstonePower::getInput($this);
		if($power < 14){
			$blockedAbove = RedstonePower::isConductor($this->getSide(Facing::UP));
			foreach(Facing::HORIZONTAL as $face){
				$side = $this->getSide($face);
				if(!$blockedAbove){
					$above = $side->getSide(Facing::UP);
					if($above instanceof self && $side->getSupportType(Facing::UP)->hasEdgeSupport()){
						$power = max($power, $above->getOutputSignalStrength() - 1);
					}
				}
				if(!RedstonePower::isConductor($side)){
					$below = $side->getSide(Facing::DOWN);
					if($below instanceof self){
						$power = max($power, $below->getOutputSignalStrength() - 1);
					}
				}
			}
		}
		if($changed || $power !== $this->signalStrength){
			$this->position->getWorld()->setBlock($this->position, $this->setOutputSignalStrength($power));
		}
	}

	private function canBeSupportedAt(Block $block) : bool{
		return $block->getAdjacentSupportType(Facing::DOWN)->hasEdgeSupport();
	}

	private static function connectsTo(Block $block, int $facing) : bool{
		if($block instanceof RedstoneRepeater || $block instanceof RedstoneComparator){
			return Facing::axis($block->getFacing()) === Facing::axis($facing);
		}
		if($block instanceof Observer){
			return $facing === $block->getFacing();
		}
		return $block instanceof RedstoneSignalEmitter;
	}

	private function getConnectionTowards(int $facing, bool $conductorAbove) : RedstoneWireConnectionType{
		$neighbour = $this->getSide($facing);
		if(!$conductorAbove && $neighbour->getSide(Facing::UP)->hasSameTypeId($this)){
			return $neighbour->getSupportType(Facing::opposite($facing)) === SupportType::FULL ?
				RedstoneWireConnectionType::UP :
				RedstoneWireConnectionType::SIDE;
		}

		if(self::connectsTo($neighbour, $facing)){
			return RedstoneWireConnectionType::SIDE;
		}

		//wire stepping down to the one below the neighbour
		if(!RedstonePower::isConductor($neighbour) && $neighbour->getSide(Facing::DOWN)->hasSameTypeId($this)){
			return RedstoneWireConnectionType::SIDE;
		}

		return RedstoneWireConnectionType::NONE;
	}

	private function recalculateConnections() : bool{
		$conductorAbove = RedstonePower::isConductor($this->getSide(Facing::UP));
		$connections = [];
		$connectedAxes = [];
		foreach(Facing::HORIZONTAL as $facing){
			$connection = $this->getConnectionTowards($facing, $conductorAbove);
			if($connection !== RedstoneWireConnectionType::NONE){
				$connectedAxes[Facing::axis($facing)] = true;
			}
			$connections[$facing] = $connection;
		}

		$changed = false;
		foreach($connections as $facing => $connection){
			//with nothing on the other axis, wire runs straight through (or as a cross when unconnected)
			$crossAxis = Facing::axis(Facing::rotateY($facing, true));
			if($connection === RedstoneWireConnectionType::NONE && !isset($connectedAxes[$crossAxis])){
				$connection = RedstoneWireConnectionType::SIDE;
			}

			if($connection !== $this->getConnection($facing)){
				$this->setConnection($facing, $connection);
				$changed = true;
			}
		}
		return $changed;
	}

	public function asItem() : Item{
		return VanillaItems::REDSTONE_DUST();
	}
}
