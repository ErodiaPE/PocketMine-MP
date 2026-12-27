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

namespace pmmp\TesterPlugin;

use pocketmine\block\EndRod;
use pocketmine\block\VanillaBlocks;
use pocketmine\entity\Location;
use pocketmine\entity\Zombie;
use pocketmine\math\Vector3;
use pocketmine\world\World;

final class WaterloggingTest extends Test{
	private World $world;
	private Vector3 $source;
	private bool $drained = false;

	public function __construct(private Main $plugin){
		parent::__construct($plugin->getLogger(), "Waterlogging", "Flow from a waterlogged slab into an end rod, then drain both");
	}

	public function run() : void{
		$this->world = $this->plugin->getServer()->getWorldManager()->getDefaultWorld() ?? throw new TestFailedException("Missing default world");
		$spawn = $this->world->getSpawnLocation();
		$this->world->getOrLoadChunkAtPosition($spawn);
		$this->source = new Vector3(($spawn->getFloorX() & ~15) + 8, $this->world->getMaxY() - 3, ($spawn->getFloorZ() & ~15) + 8);

		// Contain the flow so no water can escape into the test world.
		foreach([$this->source, $this->source->east()] as $pos){
			foreach($pos->sides() as $side){
				$this->world->setBlock($side, VanillaBlocks::STONE(), false);
			}
		}
		$this->world->setBlock($this->source->east(), VanillaBlocks::END_ROD());
		$this->world->setBlock($this->source, VanillaBlocks::WATER());
		$this->world->setBlock($this->source, VanillaBlocks::OAK_SLAB());
		$zombie = new Zombie(Location::fromObject($this->source->add(0.5, 0.5, 0.5), $this->world));
		try{
			if(!$zombie->isInWater() || $zombie->isUnderwater()){
				throw new TestFailedException("Expected water at the zombie's feet but not its eyes");
			}
		}finally{
			$zombie->close();
		}
	}

	public function tick() : void{
		$rod = $this->world->getBlock($this->source->east());
		if(!$this->drained && $rod instanceof EndRod && $rod->getWater()?->getDecay() === 1){
			$this->drained = $this->world->setWaterloggingAt($this->source->getFloorX(), $this->source->getFloorY(), $this->source->getFloorZ(), null);
			return;
		}
		$this->setResult($this->drained && $rod instanceof EndRod && $rod->getWater() === null ? self::RESULT_OK : self::RESULT_FAILED);
		foreach([$this->source, $this->source->east()] as $pos){
			foreach($pos->sides() as $side){
				$this->world->setBlock($side, VanillaBlocks::AIR(), false);
			}
		}
	}
}
