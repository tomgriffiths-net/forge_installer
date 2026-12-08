<?php
class forge_installer{
    public static function downloadVersion(string $minecraftVersion, string $specialVersion):bool{
        return downloader::downloadFile(settings::read('url') . '/' . $minecraftVersion . '-' . $specialVersion . '/forge-' . $minecraftVersion . '-' . $specialVersion . '-installer.jar', settings::read('libraryDir') . '/forge-' . $minecraftVersion . '-' . $specialVersion . '-installer.jar');
    }
    public static function init():void{
        $defaultSettings = array(
            "url" => "https://maven.minecraftforge.net/net/minecraftforge/forge",
            "libraryDir" => "mcservers/library/forge"
        );
        foreach($defaultSettings as $settingName => $settingValue){
            settings::set($settingName,$settingValue,false);
        }
    }
    public static function setSetting(string $settingName, mixed $settingValue, bool $overwrite):bool{
        return settings::set($settingName,$settingValue,$overwrite);
    }
    public static function installForge(string $minecraftVersion, string $specialVersion, string $path, bool $autoDownload = true):bool|string{
        // The installer runs with the Java the server needs, which is not always the java on PATH.
        $java = self::javaExecutable($minecraftVersion, $autoDownload);
        if(!$java){
            return false;
        }

        $jarName = 'forge-' . $minecraftVersion . '-' . $specialVersion . '-installer.jar';
        $file = settings::read('libraryDir') . '/' . $jarName;
        $i=0;
        retry:
        if(is_file($file)){
            files::copyFile($file,$path . '/' . $jarName);
            cmd::run(cmd::arg($java) . ' -jar ' . cmd::arg($path . '/' . $jarName) . ' --installServer ' . cmd::arg($path));
            @unlink($path . '/' . $jarName);
            // The installer writes its log to the current working directory, it won't exist if java failed to start.
            @unlink($jarName . '.log');
            if(is_dir($path . "/libraries")){
                return true;
            }
        }
        else{
            if($i < 2 && $autoDownload){
                self::downloadVersion($minecraftVersion,$specialVersion);
                $i++;
                goto retry;
            }
        }
        return false;
    }
    /**
     * Gets the oldest Java a Minecraft version's server runs on, using the javaRules in files/versions.json.
     *
     * @param string $minecraftVersion A Minecraft release version, e.g. 1.12.2, 1.21.4 or 26.1.
     * @return integer|null The major Java version, or null if it is not a Minecraft release version.
     */
    public static function minimumJavaVersion(string $minecraftVersion):?int{
        return self::javaRule($minecraftVersion)['java'] ?? null;
    }
    /**
     * Finds the java executable for a Minecraft version's server.
     * Uses exactly the minimum version when its rule in files/versions.json is "exact" (Forge for versions needing Java 8 only works on 8),
     * otherwise the oldest installed Java that is new enough.
     *
     * @param string $minecraftVersion A Minecraft release version, e.g. 1.12.2, 1.21.4 or 26.1.
     * @param boolean $autoInstall Install a suitable Java through e_java when none is installed.
     * @return string|null The java executable, or null if it is not a Minecraft version or a suitable Java is not installed.
     */
    public static function javaExecutable(string $minecraftVersion, bool $autoInstall = true):?string{
        $rule = self::javaRule($minecraftVersion);
        if(!$rule){
            mklog(2, "Cannot find Java for $minecraftVersion: it is not a Minecraft release version, or files/versions.json has no javaRules entry for it");
            return null;
        }

        $minimum = $rule['java'];
        $orNewer = !$rule['exact'];
        $needs = "Java $minimum" . ($orNewer ? " or newer" : "");

        $java = e_java::path($minimum, $orNewer);
        if(!$java && $autoInstall){
            // Install the first long term support version that is new enough, e.g. 17 when 16 is the minimum.
            $install = $minimum;
            if($orNewer){
                foreach(self::config()['ltsJava'] ?? [] as $lts){
                    if($lts >= $minimum){
                        $install = $lts;
                        break;
                    }
                }
            }

            mklog(1, "Minecraft $minecraftVersion needs $needs, installing Java $install");
            if(e_java::install($install)){
                $java = e_java::path($minimum, $orNewer);
            }
        }

        if(!$java){
            mklog(2, "Minecraft $minecraftVersion needs $needs, which is not installed");
        }
        return $java;
    }
    public static function listVersions():array{
        return self::config()['forgeVersions'] ?? [];
    }
    public static function listSpecialVersions(string $version):array{
        return self::listVersions()[$version] ?? [];
    }
    public static function listMinecraftVersions():array{
        $array = array();
        foreach(self::listVersions() as $version => $versionBuilds){
            $array[] = (string) $version;
        }
        return $array;
    }
    /**
     * Finds the javaRules entry covering a Minecraft version.
     *
     * @return array|null The rule (from, to, java, exact), or null if no rule covers it or it is not a release version.
     */
    private static function javaRule(string $minecraftVersion):?array{
        // Release versions only: 1.x or 1.x.y up to 1.21.11, then the year and drop number from 2026 (26.1, 26.1.1...).
        // Rejects snapshots (25w14a), pre-releases (26.1-pre1) and anything else version_compare() would misread.
        if(!preg_match('/^(1|\d{2})\.\d+(?:\.\d+)?$/', $minecraftVersion, $m)){
            return null;
        }
        // The newest rule has no end, so cap year versions at next year (99.1 is not a version).
        if($m[1] !== '1' && (int) $m[1] > (int) date('y') + 1){
            return null;
        }

        foreach(self::config()['javaRules'] ?? [] as $rule){
            if(version_compare($minecraftVersion, $rule['from'], '>=') && ($rule['to'] === null || version_compare($minecraftVersion, $rule['to'], '<='))){
                return ['from' => $rule['from'], 'to' => $rule['to'], 'java' => (int) $rule['java'], 'exact' => (bool) ($rule['exact'] ?? false)];
            }
        }
        return null;
    }
    /**
     * Reads files/versions.json: javaRules (which Java each range of Minecraft versions needs), ltsJava (Java versions to install)
     * and forgeVersions (Minecraft version => Forge versions). Edit that file for new Minecraft, Forge or Java releases.
     */
    private static function config():array{
        $config = json::readFile(__DIR__ . '/files/versions.json', false);
        if(!is_array($config)){
            mklog(3, "Failed to read forge_installer's files/versions.json");
            return [];
        }
        return $config;
    }
}