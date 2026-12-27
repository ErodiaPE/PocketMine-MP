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

namespace pocketmine\command\defaults;

use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\command\utils\InvalidCommandSyntaxException;
use pocketmine\lang\KnownTranslationFactory;
use pocketmine\permission\DefaultPermissionNames;
use pocketmine\player\Player;
use function count;
use function preg_match;
use function strtolower;

class WeatherCommand extends VanillaCommand{

	public function __construct(){
		parent::__construct(
			"weather",
			KnownTranslationFactory::commands_weather_description(),
			KnownTranslationFactory::pocketmine_command_weather_usage()
		);
		$this->setPermissions([
			DefaultPermissionNames::COMMAND_WEATHER_QUERY,
			DefaultPermissionNames::COMMAND_WEATHER_SET
		]);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		$action = strtolower($args[0] ?? "");
		if(count($args) < 1 || count($args) > ($action === "query" ? 1 : 2)){
			throw new InvalidCommandSyntaxException();
		}

		if($action === "query"){
			if($this->testPermission($sender, DefaultPermissionNames::COMMAND_WEATHER_QUERY)){
				$world = $sender instanceof Player ? $sender->getWorld() : $sender->getServer()->getWorldManager()->getDefaultWorld();
				$sender->sendMessage(KnownTranslationFactory::commands_weather_query(match(true){
					$world?->isThundering() === true => KnownTranslationFactory::commands_weather_query_thunder(),
					$world?->isRaining() === true => KnownTranslationFactory::commands_weather_query_rain(),
					default => KnownTranslationFactory::commands_weather_query_clear()
				}));
			}
			return true;
		}

		$message = match($action){
			"clear" => KnownTranslationFactory::commands_weather_clear(),
			"rain" => KnownTranslationFactory::commands_weather_rain(),
			"thunder" => KnownTranslationFactory::commands_weather_thunder(),
			default => throw new InvalidCommandSyntaxException()
		};
		if(isset($args[1]) && preg_match('/^\d+$/', $args[1]) !== 1){
			throw new InvalidCommandSyntaxException();
		}
		if(!$this->testPermission($sender, DefaultPermissionNames::COMMAND_WEATHER_SET)){
			return true;
		}
		//without a duration, the weather lasts for a natural interval
		$duration = $this->getInteger($sender, $args[1] ?? "0", 0, 0x7fffffff);
		foreach($sender->getServer()->getWorldManager()->getWorlds() as $world){
			$world->setWeather($action !== "clear", $action === "thunder", $duration);
		}
		Command::broadcastCommandMessage($sender, $message);
		return true;
	}
}
