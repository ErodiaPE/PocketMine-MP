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

namespace pocketmine\utils;

use function explode;
use function intdiv;
use function max;
use function min;
use function preg_match;
use function preg_match_all;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strtr;
use function substr;
use function trim;
use const PHP_INT_MAX;

/** @internal */
final class LinuxCpuCount{

	/** @param \Closure(string) : (string|false) $read */
	public static function detect(\Closure $read) : int{
		$status = $read("/proc/self/status");
		$processors = $status !== false && preg_match('/^Cpus_allowed_list:[ \t]*(.+)$/m', $status, $matches) === 1 ?
			self::countCpuList($matches[1]) : 0;
		if($processors === 0 && ($cpuInfo = $read("/proc/cpuinfo")) !== false){
			$processors = (int) preg_match_all('/^processor[ \t]*:[ \t]*[0-9]+$/m', $cpuInfo);
		}
		if($processors === 0 && ($present = $read("/sys/devices/system/cpu/present")) !== false){
			$processors = self::countCpuList($present);
		}
		return max(1, min($processors, self::readQuota($read)));
	}

	private static function countCpuList(string $list) : int{
		$count = 0;
		$previousEnd = -1;
		foreach(explode(",", trim($list), limit: PHP_INT_MAX) as $range){
			if(preg_match('/^([0-9]+)(?:-([0-9]+))?$/D', $range, $matches) !== 1){
				return 0;
			}
			$start = (int) $matches[1];
			$end = (int) ($matches[2] ?? $matches[1]);
			if($start <= $previousEnd || $end < $start || $end - $start >= PHP_INT_MAX - $count){
				return 0;
			}
			$count += $end - $start + 1;
			$previousEnd = $end;
		}
		return $count;
	}

	/** @param \Closure(string) : (string|false) $read */
	private static function readQuota(\Closure $read) : int{
		$memberships = $read("/proc/self/cgroup");
		$mountInfo = $read("/proc/self/mountinfo");
		if($memberships === false || $mountInfo === false){
			return PHP_INT_MAX;
		}

		$groups = [];
		foreach(explode("\n", $memberships, limit: PHP_INT_MAX) as $line){
			[, $controllers, $path] = explode(":", $line, 3) + [1 => null, 2 => null];
			if($path === null || !str_starts_with($path, "/") || str_contains("$path/", "/../")){
				continue;
			}
			if($controllers === ""){
				$groups["cgroup2"] = $path;
			}elseif(str_contains("," . $controllers . ",", ",cpu,")){
				$groups["cgroup"] = $path;
			}
		}

		$limit = PHP_INT_MAX;
		foreach(explode("\n", $mountInfo, limit: PHP_INT_MAX) as $line){
			[$pre, $post] = explode(" - ", $line, 2) + [1 => ""];
			[$type, , $options] = explode(" ", $post, 3) + [2 => ""];
			if(!isset($groups[$type]) || ($type === "cgroup" && !str_contains(",$options,", ",cpu,"))){
				continue;
			}
			[, , , $root, $mount] = explode(" ", $pre, 6) + [3 => "", 4 => ""];
			if(!str_starts_with($root, "/") || !str_starts_with($mount, "/")){
				continue;
			}
			$unescape = ["\\040" => " ", "\\011" => "\t", "\\012" => "\n", "\\134" => "\\"];
			$root = strtr($root, $unescape);
			$mount = strtr($mount, $unescape);
			$path = $groups[$type];
			if($path === "/" || $path === $root){
				$relative = "";
			}elseif($root === "/"){
				$relative = substr($path, 1);
			}elseif(str_starts_with($path, "$root/")){
				$relative = substr($path, strlen($root) + 1);
			}else{
				continue;
			}
			// A quota in any visible parent also constrains the process.
			$directory = $mount;
			$limit = min($limit, self::readQuotaDirectory($read, $directory, $type === "cgroup2"));
			if($relative !== ""){
				foreach(explode("/", $relative, limit: PHP_INT_MAX) as $segment){
					$directory .= "/" . $segment;
					$limit = min($limit, self::readQuotaDirectory($read, $directory, $type === "cgroup2"));
				}
			}
		}
		return $limit;
	}

	/** @param \Closure(string) : (string|false) $read */
	private static function readQuotaDirectory(\Closure $read, string $directory, bool $v2) : int{
		if($v2){
			$value = $read("$directory/cpu.max");
			if($value === false || preg_match('/^([0-9]+)[ \t]+([0-9]+)$/D', trim($value), $matches) !== 1){
				return PHP_INT_MAX;
			}
			$quota = (int) $matches[1];
			$period = (int) $matches[2];
		}else{
			$value = $read("$directory/cpu.cfs_quota_us");
			$interval = $read("$directory/cpu.cfs_period_us");
			$quota = $value !== false && preg_match('/^[0-9]+$/D', trim($value)) === 1 ? (int) trim($value) : 0;
			$period = $interval !== false && preg_match('/^[0-9]+$/D', trim($interval)) === 1 ? (int) trim($interval) : 0;
		}

		// Round down for worker sizing, keeping one CPU for quotas below one full CPU.
		return $quota > 0 && $period > 0 ? max(1, intdiv($quota, $period)) : PHP_INT_MAX;
	}
}
