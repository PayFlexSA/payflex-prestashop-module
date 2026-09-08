<?php
/**
 * 2007-2018 PrestaShop
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License (AFL 3.0)
 * that is bundled with this package in the file LICENSE.txt.
 * It is also available through the world-wide-web at this URL:
 * http://opensource.org/licenses/afl-3.0.php
 *
 *  @author    Payflex
 *  @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
 */

namespace PayFlex;

use Configuration;
use Module;
use PrestaShopLogger;
use Tools;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Checks GitHub for a newer published release of the module and, on request,
 * downloads and applies it in place.
 *
 * The version check is cached in Configuration and never runs more than once
 * per CHECK_INTERVAL, so admin page loads do not hit the network. All network
 * and filesystem failures are non-fatal: the check fails silently and the
 * apply step reports the error and rolls back rather than leaving a half-written
 * module directory behind.
 */
class Updater
{
    /** GitHub repository that publishes the releases (one repo serves PS8 and PS9). */
    const REPO_OWNER = 'PayFlexSA';
    const REPO_NAME = 'payflex-prestashop-module';

    /** Packagist package name, used to recognise a Composer-managed install. */
    const COMPOSER_PACKAGE = 'payflex/prestashop-gateway';

    /** Install methods returned by {@see getInstallMethod()}. */
    const METHOD_MANUAL = 'manual';
    const METHOD_COMPOSER = 'composer';

    /** Minimum time between remote version checks (seconds). */
    const CHECK_INTERVAL = 43200; // 12 hours

    /**
     * Prefix for the staging directory created alongside the module while an
     * update is applied. The leading dot keeps it out of glob() based scans,
     * and PrestaShop only treats a directory in modules/ as a module when it
     * contains a matching <name>.php, which this never does.
     */
    const WORK_PREFIX = '.payflex-update-';

    /**
     * Paths carried across an update because they describe the server's copy of
     * the module rather than the release itself.
     */
    const PRESERVED_PATHS = array('.git');

    /** Configuration keys (neutral, describe an ordinary "latest version" cache). */
    const KEY_LAST_CHECK = 'PAYFLEX_UPDATE_LAST_CHECK';
    const KEY_LATEST = 'PAYFLEX_UPDATE_LATEST';

    /** @var Module */
    protected $module;

    /** @var string|null Memoised result of detectInstallMethod(). */
    protected $installMethod;

    public function __construct(Module $module)
    {
        $this->module = $module;
    }

    /**
     * How this copy of the module got onto the server.
     *
     * @return string One of METHOD_COMPOSER or METHOD_MANUAL.
     */
    public function getInstallMethod()
    {
        if ($this->installMethod === null) {
            $this->installMethod = $this->detectInstallMethod();
        }

        return $this->installMethod;
    }

    /**
     * @return bool True when Composer owns these files and must do the updating.
     */
    public function isComposerManaged()
    {
        return $this->getInstallMethod() === self::METHOD_COMPOSER;
    }

    /**
     * The command a merchant should run to update a Composer-managed install.
     *
     * @return string
     */
    public function getComposerCommand()
    {
        return 'composer update ' . self::COMPOSER_PACKAGE;
    }

    /**
     * Decide whether Composer installed this module.
     *
     * The only trustworthy evidence is PrestaShop's root vendor/composer/installed.json:
     * the module ships its own composer.json inside every release ZIP, so the
     * presence of that file says nothing about how the module was installed.
     * Composer 2 also records where it put each package, which we verify points
     * at *this* directory - a Composer-managed copy somewhere else must not make
     * a hand-uploaded copy look managed.
     *
     * @return string
     */
    protected function detectInstallMethod()
    {
        $moduleDir = $this->canonicalise(_PS_MODULE_DIR_ . $this->module->name);
        if ($moduleDir === null) {
            return self::METHOD_MANUAL;
        }

        $root = defined('_PS_ROOT_DIR_')
            ? _PS_ROOT_DIR_
            : dirname(rtrim(_PS_MODULE_DIR_, '/\\'));
        $installedFile = rtrim($root, '/\\') . '/vendor/composer/installed.json';

        if (!is_file($installedFile) || !is_readable($installedFile)) {
            return self::METHOD_MANUAL;
        }

        $decoded = json_decode((string) file_get_contents($installedFile), true);
        if (!is_array($decoded)) {
            return self::METHOD_MANUAL;
        }

        // Composer 2 wraps the list in a "packages" key; Composer 1 is a flat array.
        $packages = isset($decoded['packages']) && is_array($decoded['packages'])
            ? $decoded['packages']
            : $decoded;

        foreach ($packages as $package) {
            if (!is_array($package) || empty($package['name'])) {
                continue;
            }
            if (strtolower((string) $package['name']) !== self::COMPOSER_PACKAGE) {
                continue;
            }

            if (isset($package['install-path'])) {
                // Recorded relative to vendor/composer/.
                $installPath = $this->canonicalise(
                    dirname($installedFile) . '/' . $package['install-path']
                );

                return ($installPath !== null && $installPath === $moduleDir)
                    ? self::METHOD_COMPOSER
                    : self::METHOD_MANUAL;
            }

            // Composer 1 records no path; the entry existing at all is the best
            // signal available.
            return self::METHOD_COMPOSER;
        }

        return self::METHOD_MANUAL;
    }

    /**
     * Resolve a path to a comparable absolute form, or null if it does not exist.
     *
     * @param string $path
     *
     * @return string|null
     */
    protected function canonicalise($path)
    {
        $resolved = @realpath($path);
        if ($resolved === false) {
            return null;
        }

        return rtrim(str_replace('\\', '/', $resolved), '/');
    }

    /**
     * Configuration keys this feature owns, so the module can clean them up on
     * uninstall.
     *
     * @return string[]
     */
    public static function configurationKeys()
    {
        return array(self::KEY_LAST_CHECK, self::KEY_LATEST);
    }

    /**
     * Return the cached latest-release info, refreshing from GitHub at most once
     * per CHECK_INTERVAL. On network/parse failure the last known cache (possibly
     * empty) is returned unchanged.
     *
     * @param bool $force Ignore the cache TTL and query now.
     *
     * @return array{version:string,download_url:string,notes_url:string,name:string}|array Empty array when nothing is known yet.
     */
    public function getLatestRelease($force = false)
    {
        $lastCheck = (int) Configuration::get(self::KEY_LAST_CHECK);
        $cached = $this->getCached();

        if (!$force && $lastCheck > 0 && (time() - $lastCheck) < self::CHECK_INTERVAL) {
            return $cached;
        }

        $fetched = $this->fetchLatestRelease();

        // Always record the attempt time so a failing request does not cause a
        // retry on every single page load (respect GitHub's rate limits).
        Configuration::updateValue(self::KEY_LAST_CHECK, time());

        if ($fetched === null) {
            return $cached;
        }

        Configuration::updateValue(self::KEY_LATEST, json_encode($fetched));

        return $fetched;
    }

    /**
     * @return array The cached release info, or an empty array.
     */
    public function getCached()
    {
        $raw = Configuration::get(self::KEY_LATEST);
        if (!$raw) {
            return array();
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : array();
    }

    /**
     * @param bool $force
     *
     * @return bool True when the latest published version is newer than the installed one.
     */
    public function isUpdateAvailable($force = false)
    {
        $latest = $this->getLatestRelease($force);
        if (empty($latest['version'])) {
            return false;
        }

        return version_compare($latest['version'], $this->module->version, '>');
    }

    /**
     * Query GitHub's "latest release" endpoint.
     *
     * @return array|null Normalised release info, or null on any failure.
     */
    protected function fetchLatestRelease()
    {
        $url = 'https://api.github.com/repos/' . self::REPO_OWNER . '/' . self::REPO_NAME . '/releases/latest';

        $response = $this->httpGet($url, array(
            'Accept: application/vnd.github+json',
            'X-GitHub-Api-Version: 2022-11-28',
        ));
        if ($response === null) {
            return null;
        }

        $data = json_decode($response, true);
        if (!is_array($data) || empty($data['tag_name'])) {
            return null;
        }

        $version = ltrim((string) $data['tag_name'], 'vV');

        // Prefer a release asset (the clean, ready-to-upload ZIP). Fall back to
        // GitHub's auto-generated source zipball if no asset is attached.
        $downloadUrl = '';
        if (!empty($data['assets']) && is_array($data['assets'])) {
            foreach ($data['assets'] as $asset) {
                if (!empty($asset['browser_download_url'])
                    && substr(strtolower((string) $asset['name']), -4) === '.zip') {
                    $downloadUrl = (string) $asset['browser_download_url'];
                    break;
                }
            }
        }

        return array(
            'version' => $version,
            'download_url' => $downloadUrl,
            'notes_url' => !empty($data['html_url']) ? (string) $data['html_url'] : '',
            'name' => !empty($data['name']) ? (string) $data['name'] : $version,
        );
    }

    /**
     * Download the latest release and swap it into place.
     *
     * The new files are staged and fully verified before anything live is
     * touched, then the two directories are swapped with a pair of rename()
     * calls. That replaces the module wholesale, so files dropped in the new
     * release do not linger, and it leaves no window in which the live
     * directory holds a mixture of old and new files.
     *
     * PrestaShop applies the module's own upgrade/upgrade-*.php scripts on the
     * next admin page load once the on-disk version is higher than the version
     * recorded in the database, so this method only replaces the files.
     *
     * Refuses to run on a Composer-managed install: overwriting those files in
     * place would leave composer.lock describing a version that is no longer on
     * disk, and the next `composer install` would silently revert the update.
     *
     * @return array{success:bool,message:string} Human-readable result.
     */
    public function applyUpdate()
    {
        if ($this->isComposerManaged()) {
            return $this->result(false, sprintf(
                $this->trans('This module is managed by Composer, so it cannot be updated from here. Run "%s" from your PrestaShop root instead.'),
                $this->getComposerCommand()
            ));
        }

        if (!$this->isUpdateAvailable(true)) {
            return $this->result(false, $this->trans('You are already running the latest version.'));
        }

        $latest = $this->getCached();
        if (empty($latest['download_url'])) {
            return $this->result(false, $this->trans('An update is available but no downloadable package was found. Please update manually from the release page.'));
        }

        $modulesDir = rtrim(_PS_MODULE_DIR_, '/\\');
        $moduleDir = $modulesDir . '/' . $this->module->name;

        // The swap renames entries inside modules/, which needs write access to
        // that directory itself and not only to the module folder.
        if (!is_writable($modulesDir) || !is_writable($moduleDir)) {
            return $this->result(false, $this->trans('The modules directory is not writable, so the update cannot be applied automatically.'));
        }

        // Staging has to sit next to the live directory: rename() cannot move a
        // directory between filesystems, and the PrestaShop cache directory is
        // not guaranteed to be on the same mount as modules/.
        $work = $modulesDir . '/' . self::WORK_PREFIX . uniqid();
        $extractDir = $work . '/extracted';
        $retiredDir = $work . '/previous';
        $zipFile = $work . '/release.zip';

        if (!@mkdir($work, 0775, true) || !@mkdir($extractDir, 0775, true)) {
            return $this->result(false, $this->trans('Could not create a temporary working directory for the update.'));
        }
        $this->denyWebAccess($work);

        // Set only when the module directory is left in a state a merchant has
        // to look at, so the evidence is not deleted from under them.
        $keepWork = false;

        try {
            // 1. Download.
            if (!$this->download($latest['download_url'], $zipFile) || !is_file($zipFile) || filesize($zipFile) === 0) {
                throw new \RuntimeException($this->trans('The update package could not be downloaded.'));
            }

            // 2. Extract into staging, never over the live directory.
            if (!Tools::ZipExtract($zipFile, $extractDir)) {
                throw new \RuntimeException($this->trans('The downloaded package could not be extracted.'));
            }

            // 3. Tools::ZipExtract reports whether extraction started, not
            //    whether it finished, so check the result against the archive
            //    itself. Without this a truncated or partly-written package
            //    would be swapped in as though it were sound.
            if (!$this->verifyExtraction($zipFile, $extractDir)) {
                throw new \RuntimeException($this->trans('The downloaded package is incomplete or damaged, so nothing was changed.'));
            }

            // 4. Locate the module inside the archive and check its version.
            $source = $this->locateModuleRoot($extractDir);
            if ($source === null) {
                throw new \RuntimeException($this->trans('The downloaded package does not look like a valid module.'));
            }

            $newVersion = $this->readModuleVersion($source);
            if ($newVersion === null) {
                throw new \RuntimeException($this->trans('The version of the downloaded package could not be determined.'));
            }

            // PrestaShop reads a module's version from its main file and only
            // falls back to config.xml, so a package where the two disagree
            // would keep announcing an update after every successful install.
            $mainVersion = $this->readMainFileVersion($source);
            if ($mainVersion !== null && version_compare($mainVersion, $newVersion, '!=')) {
                throw new \RuntimeException($this->trans('The downloaded package declares two different versions, so it was not installed.'));
            }

            if (version_compare($newVersion, $this->module->version, '<=')) {
                throw new \RuntimeException($this->trans('The downloaded package is not newer than the installed version.'));
            }

            // 5. Swap, with nothing between the two renames.
            if (!@rename($moduleDir, $retiredDir)) {
                throw new \RuntimeException($this->trans('The installed version could not be moved aside, so nothing was changed.'));
            }
            if (!@rename($source, $moduleDir)) {
                @rename($retiredDir, $moduleDir);

                throw new \RuntimeException($this->trans('The new files could not be moved into place. The installed version has been restored.'));
            }

            // 6. Confirm what actually landed, and undo the swap if it is wrong.
            $applied = $this->readModuleVersion($moduleDir);
            if ($applied === null || version_compare($applied, $newVersion, '<')) {
                if (!@rename($moduleDir, $work . '/rejected') || !@rename($retiredDir, $moduleDir)) {
                    $keepWork = true;

                    throw new \RuntimeException(sprintf(
                        $this->trans('The update failed and the installed version could not be restored automatically. A copy of it has been left in "%s".'),
                        $retiredDir
                    ));
                }

                throw new \RuntimeException($this->trans('The update could not be applied and the installed version was restored.'));
            }

            // Version control data describes the server's copy rather than the
            // release, so carry it over instead of discarding it with the old
            // directory.
            $this->carryOver($retiredDir, $moduleDir);

            // The swap keeps every path but changes every inode, so an opcache
            // configured not to revalidate timestamps would go on serving the
            // replaced code.
            $this->invalidateOpcache($moduleDir);

            $this->cleanup($work);

            return $this->result(true, sprintf(
                $this->trans('Payflex has been updated to version %s. Reload this page to finish applying the update.'),
                $applied
            ));
        } catch (\Throwable $e) {
            PrestaShopLogger::addLog('payflex: update failed (' . $e->getMessage() . ')', 3);
            if (!$keepWork) {
                $this->cleanup($work);
            }

            return $this->result(false, $e->getMessage());
        }
    }

    /**
     * Find the directory inside an extracted archive that contains the module's
     * main file (handles a top-level "payflex/" folder or a flat archive).
     *
     * @param string $extractDir
     *
     * @return string|null
     */
    protected function locateModuleRoot($extractDir)
    {
        $main = $this->module->name . '.php';

        if (is_file($extractDir . '/' . $main)) {
            return $extractDir;
        }

        foreach ((array) glob($extractDir . '/*', GLOB_ONLYDIR) as $dir) {
            if (is_file($dir . '/' . $main)) {
                return $dir;
            }
        }

        return null;
    }

    /**
     * Check that an extracted archive is complete: every file it lists must be
     * on disk at exactly the size the archive recorded.
     *
     * @param string $zipFile
     * @param string $extractDir
     *
     * @return bool
     */
    protected function verifyExtraction($zipFile, $extractDir)
    {
        if (!class_exists('ZipArchive')) {
            return false;
        }

        $zip = new \ZipArchive();
        if ($zip->open($zipFile) !== true) {
            return false;
        }

        $complete = true;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->statIndex($i);
            if ($entry === false || !isset($entry['name'])) {
                $complete = false;
                break;
            }

            $name = str_replace('\\', '/', (string) $entry['name']);

            // Refuse any entry that could resolve outside the staging directory.
            if ($name === '' || $name[0] === '/' || strpos($name, '../') !== false) {
                $complete = false;
                break;
            }

            // Directory entries have nothing to compare.
            if (substr($name, -1) === '/') {
                continue;
            }

            $path = $extractDir . '/' . $name;
            if (!is_file($path) || filesize($path) !== (int) $entry['size']) {
                $complete = false;
                break;
            }
        }
        $zip->close();

        return $complete;
    }

    /**
     * Read the version a module declares in its main file, without executing it.
     *
     * @param string $dir
     *
     * @return string|null
     */
    protected function readMainFileVersion($dir)
    {
        $file = $dir . '/' . $this->module->name . '.php';
        if (!is_file($file)) {
            return null;
        }

        $matched = preg_match(
            '/\$this->version\s*=\s*[\'"]([0-9][^\'"]*)[\'"]/',
            (string) file_get_contents($file),
            $matches
        );

        return $matched ? $matches[1] : null;
    }

    /**
     * Keep a working directory's contents from being served over HTTP for the
     * few seconds it exists inside modules/.
     *
     * @param string $dir
     */
    protected function denyWebAccess($dir)
    {
        @file_put_contents(
            $dir . '/.htaccess',
            "<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n"
            . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
        );
    }

    /**
     * Move the paths listed in PRESERVED_PATHS out of the replaced directory and
     * into the newly installed one.
     *
     * @param string $from Retired module directory.
     * @param string $to   Newly installed module directory.
     */
    protected function carryOver($from, $to)
    {
        foreach (self::PRESERVED_PATHS as $relative) {
            $source = $from . '/' . $relative;
            $target = $to . '/' . $relative;

            if (file_exists($source) && !file_exists($target)) {
                @rename($source, $target);
            }
        }
    }

    /**
     * Drop the swapped-in files from the opcode cache.
     *
     * @param string $dir
     */
    protected function invalidateOpcache($dir)
    {
        if (!function_exists('opcache_invalidate')) {
            return;
        }

        try {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ($files as $file) {
                if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
                    @opcache_invalidate($file->getPathname(), true);
                }
            }
        } catch (\Exception $e) {
            // A stale entry is recoverable and PHP revalidates by timestamp in
            // the default configuration, so this is not worth failing over.
        }
    }

    /**
     * Read a module's version from its config.xml without executing any code.
     *
     * @param string $dir
     *
     * @return string|null
     */
    protected function readModuleVersion($dir)
    {
        $configFile = $dir . '/config.xml';
        if (!is_file($configFile)) {
            return null;
        }

        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string((string) file_get_contents($configFile));
        libxml_use_internal_errors($previous);

        if ($xml === false || !isset($xml->version)) {
            return null;
        }

        $version = trim((string) $xml->version);

        return $version === '' ? null : $version;
    }

    /**
     * @param string $work Working directory to remove.
     */
    protected function cleanup($work)
    {
        if (is_dir($work)) {
            Tools::deleteDirectory($work);
        }
    }

    /**
     * Perform an HTTPS GET and return the body, or null on any error / non-200.
     *
     * @param string   $url
     * @param string[] $headers
     *
     * @return string|null
     */
    protected function httpGet($url, array $headers = array())
    {
        if (!extension_loaded('curl')) {
            return null;
        }

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, 1);
        curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 1);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_SSLVERSION, CURL_SSLVERSION_TLSv1_2);
        curl_setopt($ch, CURLOPT_USERAGENT, 'payflex-prestashop-module');
        curl_setopt($ch, CURLOPT_HTTPHEADER, array_merge(array('Accept: */*'), $headers));

        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        curl_close($ch);

        if ($errno !== 0 || $code < 200 || $code >= 300 || !is_string($body) || $body === '') {
            return null;
        }

        return $body;
    }

    /**
     * Download a URL to a local file over HTTPS. Returns false on any error.
     *
     * @param string $url
     * @param string $destination
     *
     * @return bool
     */
    protected function download($url, $destination)
    {
        if (!extension_loaded('curl')) {
            return false;
        }

        $fp = @fopen($destination, 'wb');
        if ($fp === false) {
            return false;
        }

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_FILE, $fp);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, 1);
        curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
        curl_setopt($ch, CURLOPT_TIMEOUT, 300);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 1);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_SSLVERSION, CURL_SSLVERSION_TLSv1_2);
        curl_setopt($ch, CURLOPT_USERAGENT, 'payflex-prestashop-module');
        curl_setopt($ch, CURLOPT_HTTPHEADER, array('Accept: application/octet-stream'));

        $ok = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        curl_close($ch);
        fclose($fp);

        if ($ok === false || $errno !== 0 || $code < 200 || $code >= 300) {
            @unlink($destination);

            return false;
        }

        return true;
    }

    /**
     * @param bool   $success
     * @param string $message
     *
     * @return array{success:bool,message:string}
     */
    protected function result($success, $message)
    {
        return array('success' => (bool) $success, 'message' => $message);
    }

    /**
     * Translate a string through the owning module.
     *
     * @param string $string
     *
     * @return string
     */
    protected function trans($string)
    {
        return $this->module->l($string, 'updater');
    }
}
