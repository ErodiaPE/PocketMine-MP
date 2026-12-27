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

namespace pocketmine\world;

use function is_bool;
use function is_int;
use function preg_match;
use function strtolower;

/** The Bedrock game rules which have an effect on this server. The values are the names used by /gamerule. */
enum GameRule : string{
	case DO_DAYLIGHT_CYCLE = "doDaylightCycle";
	case DO_ENTITY_DROPS = "doEntityDrops";
	case DO_FIRE_TICK = "doFireTick";
	case DO_IMMEDIATE_RESPAWN = "doImmediateRespawn";
	case DO_MOB_LOOT = "doMobLoot";
	case DO_TILE_DROPS = "doTileDrops";
	case DO_WEATHER_CYCLE = "doWeatherCycle";
	case DROWNING_DAMAGE = "drowningDamage";
	case FALL_DAMAGE = "fallDamage";
	case FIRE_DAMAGE = "fireDamage";
	case FREEZE_DAMAGE = "freezeDamage";
	case KEEP_INVENTORY = "keepInventory";
	case NATURAL_REGENERATION = "naturalRegeneration";
	case PLAYERS_SLEEPING_PERCENTAGE = "playersSleepingPercentage";
	case PROJECTILES_CAN_BREAK_BLOCKS = "projectilesCanBreakBlocks";
	case PVP = "pvp";
	case RANDOM_TICK_SPEED = "randomTickSpeed";
	case RESPAWN_BLOCKS_EXPLODE = "respawnBlocksExplode";
	case SEND_COMMAND_FEEDBACK = "sendCommandFeedback";
	case SHOW_COORDINATES = "showCoordinates";
	case SHOW_DAYS_PLAYED = "showDaysPlayed";
	case SHOW_DEATH_MESSAGES = "showDeathMessages";
	case SHOW_TAGS = "showTags";
	case TNT_EXPLODES = "tntExplodes";

	public static function fromName(string $name) : ?self{
		foreach(self::cases() as $rule){
			if(strtolower($rule->value) === strtolower($name)){
				return $rule;
			}
		}
		return null;
	}

	public function getDefault() : bool|int{
		return match($this){
			self::PLAYERS_SLEEPING_PERCENTAGE => 100,
			self::RANDOM_TICK_SPEED => World::DEFAULT_TICKED_BLOCKS_PER_SUBCHUNK_PER_TICK,
			self::DO_IMMEDIATE_RESPAWN, self::KEEP_INVENTORY, self::SHOW_COORDINATES, self::SHOW_DAYS_PLAYED => false,
			default => true
		};
	}

	/** Returns the highest value accepted by an integer rule. The lowest is always 0. */
	private function getMaximum() : int{
		return $this === self::RANDOM_TICK_SPEED ? 4096 : 0x7fffffff;
	}

	public function isValid(bool|int $value) : bool{
		return is_int($value) ? is_int($this->getDefault()) && $value >= 0 && $value <= $this->getMaximum() : is_bool($this->getDefault());
	}

	/** Returns null if the text isn't an acceptable value for this rule. */
	public function parse(string $text) : bool|int|null{
		$value = match(strtolower($text)){
			"true" => true,
			"false" => false,
			default => preg_match('/^\d{1,10}$/', $text) === 1 ? (int) $text : null
		};
		return $value !== null && $this->isValid($value) ? $value : null;
	}
}
