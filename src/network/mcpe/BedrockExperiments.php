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

namespace pocketmine\network\mcpe;

use pocketmine\network\mcpe\protocol\types\Experiments;
use pocketmine\utils\Utils;
use function is_array;
use function is_bool;
use function is_string;
use function preg_match;

/**
 * Bedrock requires the same experiment flags during resource pack negotiation and world startup.
 */
final class BedrockExperiments{
	public const OFFHAND_PARITY = "offhand_parity";

	private Experiments $experiments;

	public function __construct(mixed $settings, \Logger $logger){
		if(!is_array($settings)){
			$logger->warning("Expected a mapping of Bedrock experiment IDs to booleans in pocketmine.yml under 'experiments'");
			$settings = [];
		}

		$enabled = [];
		foreach(Utils::promoteKeys($settings) as $id => $value){
			if(!is_string($id) || preg_match('/^[a-z][a-z0-9_]*$/D', $id) !== 1 || !is_bool($value)){
				$logger->warning("Ignoring invalid experiment '$id' in pocketmine.yml. Use a Bedrock experiment ID and true or false.");
				continue;
			}
			if($value){
				$enabled[$id] = true;
			}
		}

		if(isset($enabled[self::OFFHAND_PARITY])){
			//26.70 uses the data-driven vanilla item definitions for off-hand interactions.
			$enabled["data_driven_vanilla_blocks_and_items"] = true;
		}
		$this->experiments = new Experiments($enabled, $enabled !== []);
	}

	public function isEnabled(string $id) : bool{
		return $this->experiments->getExperiments()[$id] ?? false;
	}

	public function toNetwork() : Experiments{
		return $this->experiments;
	}
}
