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

namespace pocketmine\item;

use pocketmine\block\Block;
use pocketmine\entity\Entity;
use pocketmine\entity\EntityFactory;
use pocketmine\entity\Location;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\utils\AssumptionFailedError;
use pocketmine\world\World;

final class VanillaSpawnEgg extends SpawnEgg{

	public function __construct(
		ItemIdentifier $identifier,
		string $name,
		private readonly string $entityTypeId
	){
		parent::__construct($identifier, $name);
	}

	/** Returns the Bedrock entity identifier represented by this egg. */
	public function getEntityTypeId() : string{
		return $this->entityTypeId;
	}

	public function canSpawnEntity() : bool{
		return EntityFactory::getVanillaMobFactory($this->entityTypeId) !== null;
	}

	protected function createEntity(World $world, Vector3 $pos, float $yaw, float $pitch) : Entity{
		$factory = EntityFactory::getVanillaMobFactory($this->entityTypeId) ?? throw new AssumptionFailedError("No entity factory for $this->entityTypeId");
		return $factory(Location::fromObject($pos, $world, $yaw, $pitch));
	}

	public function onInteractBlock(Player $player, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, array &$returnedItems) : ItemUseResult{
		if(!$this->canSpawnEntity()){
			return ItemUseResult::NONE;
		}

		return parent::onInteractBlock($player, $blockReplace, $blockClicked, $face, $clickVector, $returnedItems);
	}
}
