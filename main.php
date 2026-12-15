<?php
class forge_installer{
    private const FAILED_LIST_RETRY_SECONDS = 300;

    private static $fetched = []; // url => ['time' => when it was read, 'body' => string or null, 'failed' => bool]
    private static $lastError = "";

    public static function downloadVersion(string $minecraftVersion, string $specialVersion):bool{
        if(!self::validVersion($minecraftVersion, $specialVersion)){
            self::fail("Forge " . $minecraftVersion . "-" . $specialVersion . " isn't a valid Forge version");
            return false;
        }
        self::$lastError = "";
        $file = settings::read('libraryDir') . '/forge-' . $minecraftVersion . '-' . $specialVersion . '-installer.jar';
        $download = $file . '.download';
        @unlink($download);
        if(!downloader::downloadFile(settings::read('url') . '/' . $minecraftVersion . '-' . $specialVersion . '/forge-' . $minecraftVersion . '-' . $specialVersion . '-installer.jar', $download)){
            self::fail("Failed to download the Forge " . $minecraftVersion . "-" . $specialVersion . " installer");
            return false;
        }
        if((string) @file_get_contents($download, false, null, 0, 2) !== "PK" || !@rename($download, $file)){
            @unlink($download);
            self::fail("The Forge " . $minecraftVersion . "-" . $specialVersion . " installer that was downloaded isn't a jar file");
            return false;
        }
        return true;
    }
    public static function init():void{
        $defaultSettings = array(
            "url" => "https://maven.minecraftforge.net/net/minecraftforge/forge",
            "promotionsUrl" => "https://files.minecraftforge.net/net/minecraftforge/forge/promotions_slim.json",
            "libraryDir" => "mcservers/library/forge",
            "listCacheMinutes" => 60
        );
        foreach($defaultSettings as $settingName => $settingValue){
            settings::set($settingName,$settingValue,false);
        }
    }
    public static function setSetting(string $settingName, mixed $settingValue, bool $overwrite):bool{
        return settings::set($settingName,$settingValue,$overwrite);
    }
    /**
     * Why the last downloadVersion() or installForge() failed, "" if it didn't.
     */
    public static function lastError():string{
        return self::$lastError;
    }
    /**
     * Logs why something failed, and keeps it for lastError().
     */
    private static function fail(string $error):void{
        self::$lastError = $error;
        mklog(2, $error);
    }
    /**
     * Installs a Forge server into a folder, or another Forge version into a server's folder to update it: the new version's
     * libraries are added next to the old ones and nothing else in the folder is touched.
     * The installer's output is saved to installer.log in the folder.
     *
     * @param string $minecraftVersion The Minecraft version, e.g. 1.20.1.
     * @param string $specialVersion The Forge version, e.g. 47.3.0.
     * @param string $path The server's folder.
     * @param boolean $autoDownload Download the installer, and install the Java it needs, if they aren't there already.
     * @return boolean Whether the installer finished and that version's libraries are there.
     */
    public static function installForge(string $minecraftVersion, string $specialVersion, string $path, bool $autoDownload = true):bool|string{
        self::$lastError = "";
        if(!self::validVersion($minecraftVersion, $specialVersion)){
            self::fail("Forge " . $minecraftVersion . "-" . $specialVersion . " isn't a valid Forge version");
            return false;
        }

        // The installer runs with the Java the server needs, which is not always the java on PATH.
        $java = self::javaExecutable($minecraftVersion, $autoDownload);
        if(!$java){
            return false;
        }

        $jarName = 'forge-' . $minecraftVersion . '-' . $specialVersion . '-installer.jar';
        $file = settings::read('libraryDir') . '/' . $jarName;
        if(!is_file($file) && (!$autoDownload || !self::downloadVersion($minecraftVersion, $specialVersion))){
            if(self::$lastError === ""){
                self::fail("The Forge " . $minecraftVersion . "-" . $specialVersion . " installer isn't in " . settings::read('libraryDir'));
            }
            return false;
        }
        if(!is_dir($path) && !files::mkFolder($path)){
            self::fail("Failed to make " . $path);
            return false;
        }

        $installer = $path . '/' . $jarName;
        if(!files::copyFile($file, $installer)){
            self::fail("Failed to copy the Forge installer to " . $path);
            return false;
        }
        $log = $path . '/installer.log';
        mklog(1, "Installing Forge " . $minecraftVersion . "-" . $specialVersion . " in " . $path);
        $exit = self::runLogged([$java, '-jar', $installer, '--installServer', $path], $path, $log);
        @unlink($installer);
        // The installer writes its own log next to where it is run from too.
        @unlink($installer . '.log');

        // Minecraft 1.17 and newer have a folder for each Forge version, older ones only a libraries folder.
        $installed = self::isModern($minecraftVersion) ? $path . '/libraries/net/minecraftforge/forge/' . $minecraftVersion . '-' . $specialVersion : $path . '/libraries';
        if($exit !== 0 || !is_dir($installed)){
            self::fail("Installing Forge " . $minecraftVersion . "-" . $specialVersion . " failed (" . ($exit === 0 ? "the installer finished, but " . $installed . " isn't there" : ($exit === -1 ? "Java couldn't be started" : "the installer exited with " . $exit)) . "), see " . $log);
            mklog(2, "The end of " . $log . self::lastLines($log));
            return false;
        }
        return true;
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
            self::fail("Minecraft $minecraftVersion needs $needs, which is not installed");
        }
        return $java;
    }
    /**
     * Lists the Forge versions servers can be made with: those for Minecraft 1.17 and newer, which start from an arguments file or shim jar.
     * Read from Forge's Maven repository (again after listCacheMinutes), or files/versions.json when it can't be reached and it was never read.
     *
     * @param boolean $refresh Read the list from Forge's Maven repository again, even if it was read recently.
     * @return array Minecraft version => Forge versions, both newest first.
     */
    public static function listVersions(bool $refresh=false):array{
        $versions = [];
        foreach(self::mavenVersions($refresh) as $version){
            // e.g. 1.20.1-47.3.0 or 26.1.2-64.1.5. Older ones look different (1.12.2-14.23.5.2859, 1.7.10-10.13.4.1614-1.7.10).
            if(preg_match('/^(\d+\.\d+(?:\.\d+)?)-(\d+\.\d+\.\d+)$/', $version, $match) === 1 && self::isModern($match[1])){
                $versions[$match[1]][] = $match[2];
            }
        }
        if($versions === []){
            foreach(self::config()['forgeVersions'] ?? [] as $minecraftVersion => $builds){
                if(self::isModern((string) $minecraftVersion) && is_array($builds)){
                    $versions[(string) $minecraftVersion] = $builds;
                }
            }
        }

        foreach($versions as $minecraftVersion => $builds){
            $builds = array_values(array_unique(array_map('strval', $builds)));
            usort($builds, fn($a, $b) => version_compare($b, $a));
            $versions[$minecraftVersion] = $builds;
        }
        uksort($versions, fn($a, $b) => version_compare((string) $b, (string) $a));
        return $versions;
    }
    public static function listSpecialVersions(string $version):array{
        return self::listVersions()[$version] ?? [];
    }
    public static function listMinecraftVersions():array{
        return array_map('strval', array_keys(self::listVersions()));
    }
    /**
     * The newest Forge version for a Minecraft version, or null if there are none.
     */
    public static function defaultBuild(string $minecraftVersion):?string{
        return self::recommendedBuild($minecraftVersion) ?? self::listSpecialVersions($minecraftVersion)[0] ?? null;
    }
    /**
     * The Forge version Forge recommends for a Minecraft version, from its promotions_slim.json (the recommended and latest
     * labels on its website). Not every Minecraft version has one.
     *
     * @return string|null The Forge version, e.g. 47.4.28, or null if there is none or it isn't in the list of versions.
     */
    public static function recommendedBuild(string $minecraftVersion):?string{
        $body = self::cachedFetch((string) settings::read('promotionsUrl'), 'promotions_slim.json', false, fn($body) => is_array(json_decode($body, true)['promos'] ?? null), "the recommended Forge versions");
        $promos = $body === null ? null : (json_decode($body, true)['promos'] ?? null);
        $recommended = is_array($promos) ? ($promos[$minecraftVersion . '-recommended'] ?? null) : null;
        if(!is_string($recommended) || !in_array($recommended, self::listSpecialVersions($minecraftVersion), true)){
            return null;
        }
        return $recommended;
    }
    /**
     * Whether Forge for a Minecraft version is installed with a folder for each Forge version: 1.17 and newer.
     */
    private static function isModern(string $minecraftVersion):bool{
        if(preg_match('/^1\.(\d+)(?:\.\d+)?$/', $minecraftVersion, $match) === 1){
            return (int) $match[1] >= 17;
        }
        return preg_match('/^\d{2}\.\d+(?:\.\d+)?$/', $minecraftVersion) === 1;
    }
    /**
     * Whether a Minecraft and Forge version are safe to put in file names and commands.
     */
    private static function validVersion(string $minecraftVersion, string $specialVersion):bool{
        return preg_match('/^\d+\.\d+(?:\.\d+)?$/', $minecraftVersion) === 1 && preg_match('/^\d+(?:\.\d+){1,3}$/', $specialVersion) === 1;
    }
    /**
     * The versions in Forge's maven-metadata.xml, saved in the library folder for when Forge's Maven repository can't be reached.
     */
    private static function mavenVersions(bool $refresh):array{
        $url = rtrim((string) settings::read('url'), '/') . '/maven-metadata.xml';
        $body = self::cachedFetch($url, 'maven-metadata.xml', $refresh, fn($body) => str_contains($body, '<versioning>'), "the Forge versions");
        if($body === null){
            return [];
        }
        preg_match_all('/<version>\s*([^<\s]+)\s*<\/version>/', $body, $matches);
        return $matches[1];
    }
    /**
     * Reads a file from the web, again after listCacheMinutes, saving it in the library folder for when it can't be reached.
     *
     * @param callable $looksRight Whether what was read is the file wanted, rather than an error page.
     * @return string|null What was read or saved last time, or null if neither.
     */
    private static function cachedFetch(string $url, string $cacheName, bool $refresh, callable $looksRight, string $what):?string{
        $cacheFile = rtrim((string) settings::read('libraryDir'), '/\\') . '/' . $cacheName;
        $minutes = settings::read('listCacheMinutes');
        $seconds = (is_int($minutes) && $minutes >= 0 ? $minutes : 60) * 60;

        $known = self::$fetched[$url] ?? null;
        $fresh = is_array($known) && time() - $known['time'] < ($known['failed'] ? self::FAILED_LIST_RETRY_SECONDS : $seconds);
        if(!$fresh && !$refresh && is_file($cacheFile) && time() - (int) @filemtime($cacheFile) < $seconds){
            $body = @file_get_contents($cacheFile);
            if(is_string($body)){
                $known = self::$fetched[$url] = ['time' => (int) filemtime($cacheFile), 'body' => $body, 'failed' => false];
                $fresh = true;
            }
        }
        if(!$fresh || $refresh){
            $body = self::fetch($url);
            if(is_string($body) && $looksRight($body)){
                if(files::ensureFolder(dirname($cacheFile))){
                    @file_put_contents($cacheFile . '.tmp', $body);
                    if(!@rename($cacheFile . '.tmp', $cacheFile)){
                        @unlink($cacheFile . '.tmp');
                    }
                }
                $known = self::$fetched[$url] = ['time' => time(), 'body' => $body, 'failed' => false];
            }
            else{
                $saved = is_file($cacheFile) ? @file_get_contents($cacheFile) : false;
                mklog(2, "Failed to read " . $what . " from " . $url . (is_string($saved) ? ", using what was saved " . date("Y-m-d H:i", (int) filemtime($cacheFile)) : ""));
                $known = self::$fetched[$url] = ['time' => time(), 'body' => is_string($saved) ? $saved : null, 'failed' => true];
            }
        }
        return is_string($known['body'] ?? null) ? $known['body'] : null;
    }
    private static function fetch(string $url):?string{
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_FAILONERROR => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_USERAGENT => method_exists('downloader', 'userAgent') ? downloader::userAgent() : "PHP-CLI forge_installer"
        ]);
        $body = curl_exec($curl);
        if(!is_string($body)){
            mklog(0, "Failed to read " . $url . ": " . curl_error($curl));
            $body = null;
        }
        curl_close($curl);
        return $body;
    }
    /**
     * Runs a program with its output saved to a file.
     *
     * @return integer The program's exit code, or -1 if it couldn't be started.
     */
    private static function runLogged(array $command, string $cwd, string $log):int{
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = @proc_open($command, [0 => ['file', $null, 'r'], 1 => ['file', $log, 'w'], 2 => ['redirect', 1]], $pipes, $cwd);
        if(!is_resource($process)){
            return -1;
        }
        return proc_close($process);
    }
    private static function lastLines(string $log, int $count=5):string{
        $lines = @file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if(!is_array($lines) || $lines === []){
            return "";
        }
        return ":\n" . implode("\n", array_slice($lines, -$count));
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
     * and forgeVersions (Minecraft version => Forge versions, only used when Forge's Maven repository has never been reached).
     * Edit javaRules for new Minecraft or Java releases.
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
