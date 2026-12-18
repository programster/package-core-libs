<?php

/*
 * Library just for filesystem operations.
 */

namespace Programster\CoreLibs;


use Programster\CoreLibs\Enums\DataSizeUnitEnum;
use Programster\CoreLibs\Enums\FileLockTypeEnum;
use Programster\CoreLibs\Enums\FileDeletionOperationEnum;
use Programster\CoreLibs\Enums\FileDeletionProblemEnum;
use Programster\CoreLibs\Enums\MemoryTypeEnum;
use Programster\CoreLibs\Enums\PreserveOwnershipEnum;
use Programster\CoreLibs\Enums\UseSystemTempDirEnum;
use Programster\CoreLibs\Enums\ZipCompressionEnum;
use Programster\CoreLibs\Exceptions\DirectoryNotDeletableException;
use Programster\CoreLibs\Exceptions\DirectoryNotMovableException;
use Programster\CoreLibs\Exceptions\MoveCancelledException;
use Programster\CoreLibs\Models\MoveListenerInterface;
use Programster\CoreLibs\Models\ZipCompressionEnumCollection;
use Programster\CoreLibs\Models\FileDeletionProblem;
use Programster\CoreLibs\Exceptions\BadFilePermissionsException;
use Programster\CoreLibs\Exceptions\CommandFailedException;
use Programster\CoreLibs\Exceptions\CoreLibsException;
use Programster\CoreLibs\Exceptions\FileAlreadyExistsException;
use Programster\CoreLibs\Exceptions\DirectoryDoesNotExistException;
use Programster\CoreLibs\Exceptions\FileDoesNotExistException;
use Programster\CoreLibs\Exceptions\MissingExtensionException;
use Programster\CoreLibs\Exceptions\NoFileExtensionException;
use Programster\CoreLibs\Exceptions\NotEnoughDiskSpaceException;
use Programster\CoreLibs\Exceptions\FilesystemException;
use Programster\CoreLibs\Exceptions\UnsupportedPlatformException;
use Programster\CoreLibs\Exceptions\ZipTooLargeException;
use Programster\CoreLibs\Models\Directory;
use Programster\CoreLibs\Models\File;
use Programster\CoreLibs\Exceptions\BadArgumentException;
use ZipArchive;

final class Filesystem
{
    # A PowerShell script that prints a symlink's target as it is stored (so a relative one stays relative), which PHP's
    # readlink() can't on Windows. The link's path is read from stdin, and both are base64 of UTF-8, so no character
    # can be mangled on the way, and the path is never part of the command.
    private const string WINDOWS_LINK_TARGET_SCRIPT = '$ErrorActionPreference = "Stop"; '
        . '$path = [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String([Console]::In.ReadLine())); '
        . '$target = @((Get-Item -LiteralPath $path -Force).Target)[0]; '
        . '[Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes([string]$target))';


    # The file type and permissions of a symlink (S_IFLNK and 0777), as stored in zip entries.
    private const int SYMLINK_MODE = 0120777;

    private const MAX_DELETION_PROBLEMS = 100;
    private static array $s_fileLocks = [];


    /**
     * Retrieves a list of all the directories within the specified directory. It does not include
     * the dot directories (. and ..), and does not return any files.
     * A symlink to a directory is listed as a directory. With $recursive, it is only gone into if
     * $followSymlinks is true, and even then, never if it points back up to a directory it is inside
     * (e.g. ".."), which would otherwise go round in circles.
     *
     * @param string $path - the path to the directory that we want to search.
     *
     * @param bool $recursive - whether to recursively loop through the directories to find more.
     *
     * @param bool $includePath - set to true to include the full path to the dir, not just the dir
     * name. The paths are absolute (a relative $path is taken from the current directory), and keep
     * any symlinks in $path, rather than being resolved to the real path. Directories found by
     * following a symlink are given under the symlink's path.
     *
     * @param bool $followSymlinks - with $recursive, whether to go into symlinks to directories too.
     * Defaults to false.
     *
     * @param bool $skipUnreadable - with $recursive, whether to leave out the contents of any
     * subdirectory that can't be read, rather than throwing. Defaults to false, so that an
     * incomplete list is never returned without the caller asking for one. The directory given is
     * always read, or this throws.
     *
     * @param bool $resolveSymlinks - whether to give the paths under their real paths (with
     * symlinks resolved), rather than keeping any symlinks in the path given, and giving what was
     * found by following a symlink under the symlink's path. A symlink found inside is still listed
     * as the link itself (under its directory's real path), rather than as what it points to.
     * Either way, the paths use "/" as the separator, including on Windows. Defaults to false.
     *
     * @return array<string> - list of directories within the specified path, in no particular order.
     *
     * @throws DirectoryDoesNotExistException - if there is no directory at $path.
     *
     * @throws FilesystemException - if the directory can't be opened, e.g. because it can't be read,
     * or (with $recursive, unless $skipUnreadable is true) one of the subdirectories gone into
     * can't be, so the list would be incomplete.
     */
    public static function getDirectories(
        string $path,
        bool $recursive = false,
        bool $includePath = true,
        bool $followSymlinks = false,
        bool $skipUnreadable = false,
        bool $resolveSymlinks = false
    ): array
    {
        # Throw rather than returning an empty list (with a warning), so that a missing or unreadable directory
        # can't be mistaken for an empty one.
        if (!is_dir($path))
        {
            throw new DirectoryDoesNotExistException("There is no directory at {$path}.");
        }

        # List from the path as given, made absolute, so the paths given back keep any symlinks in it. The real path
        # is only used to spot symlinks pointing back up.
        $realPath = realpath($path);
        $startPath = $resolveSymlinks ? self::normalisePath($realPath) : self::absolutePathKeepingSymlinks($path);
        $directories = [];

        # The directories still to look in, each with the real paths of the directories it is inside in this
        # listing, so that a symlink back up to one of them isn't gone into.
        $toList = [[$startPath, [$realPath]]];

        while (count($toList) > 0)
        {
            [$directory, $ancestors] = array_shift($toList);

            foreach (self::readListedDirectory($directory, $directory !== $startPath, $skipUnreadable) as $entry)
            {
                $entryPath = "{$directory}/{$entry}";

                if (is_dir($entryPath))
                {
                    $directories[] = $includePath ? $entryPath : $entry;

                    if (self::shouldGoInto($entryPath, $recursive, $followSymlinks, $ancestors))
                    {
                        $realEntryPath = realpath($entryPath);
                        $listFrom = $resolveSymlinks ? self::normalisePath($realEntryPath) : $entryPath;
                        $toList[] = [$listFrom, array_merge($ancestors, [$realEntryPath])];
                    }
                }
            }
        }

        return $directories;
    }


    /**
     * An alias for getDirectories(), for those who look for "list" (as with ls) rather than "get".
     * See getDirectories() for how it works.
     *
     * @param string $path - the path to the directory that we want to search.
     *
     * @param bool $recursive - whether to recursively loop through the directories to find more.
     *
     * @param bool $includePath - set to true to include the full path to the dir, not just the dir
     * name.
     *
     * @param bool $followSymlinks - with $recursive, whether to go into symlinks to directories too.
     * Defaults to false.
     *
     * @param bool $skipUnreadable - with $recursive, whether to leave out the contents of any
     * subdirectory that can't be read, rather than throwing. Defaults to false, so that an
     * incomplete list is never returned without the caller asking for one. The directory given is
     * always read, or this throws.
     *
     * @param bool $resolveSymlinks - whether to give the paths under their real paths (with
     * symlinks resolved), rather than keeping any symlinks in the path given, and giving what was
     * found by following a symlink under the symlink's path. A symlink found inside is still listed
     * as the link itself (under its directory's real path), rather than as what it points to.
     * Either way, the paths use "/" as the separator, including on Windows. Defaults to false.
     *
     * @return array<string> - list of directories within the specified path, in no particular order.
     *
     * @throws DirectoryDoesNotExistException - if there is no directory at $path.
     *
     * @throws FilesystemException - if the directory can't be opened, e.g. because it can't be read,
     * or (with $recursive, unless $skipUnreadable is true) one of the subdirectories gone into
     * can't be, so the list would be incomplete.
     */
    public static function listDirectories(
        string $path,
        bool $recursive = false,
        bool $includePath = true,
        bool $followSymlinks = false,
        bool $skipUnreadable = false,
        bool $resolveSymlinks = false
    ): array
    {
        return self::getDirectories(
            $path,
            $recursive,
            $includePath,
            $followSymlinks,
            $skipUnreadable,
            $resolveSymlinks
        );
    }


    /**
     * Retrieves an array list of files/folders within the specified directory.
     *   Consider using the following instead:
     *   $directory = new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::CURRENT_AS_SELF);
     *   $iterator = new RecursiveIteratorIterator($directory, RecursiveIteratorIterator::CHILD_FIRST);
     *
     * A symlink to a directory is treated as a directory. With $recursive, it is only gone into if
     * $followSymlinks is true, and even then, never if it points back up to a directory it is inside
     * (e.g. ".."), which would otherwise go round in circles.
     *
     * @param string $dir - the path to the directory you wish to find the contents of.
     *
     * @param bool $recursive - whether we go through into each subfolder and retrieve its contents.
     *
     * @param bool $includePath - whether we output the path to the entry such as '/folder/text.txt'
     * instead of just 'text.txt'. The paths are absolute (a relative $dir is taken from the current
     * directory), and keep any symlinks in $dir, rather than being resolved to the real path.
     * Entries found by following a symlink are given under the symlink's path.
     *
     * @param bool $onlyFiles - whether to leave the directories themselves out of the returned list
     *
     * @param bool $includeHiddenFilesAndFolders - if false, then this will not include hidden files
     * and folders (those starting with '.')
     *
     * @param bool $followSymlinks - with $recursive, whether to go into symlinks to directories too.
     * Defaults to false.
     *
     * @param bool $skipUnreadable - with $recursive, whether to leave out the contents of any
     * subdirectory that can't be read, rather than throwing. Defaults to false, so that an
     * incomplete list is never returned without the caller asking for one. The directory given is
     * always read, or this throws.
     *
     * @param bool $resolveSymlinks - whether to give the paths under their real paths (with
     * symlinks resolved), rather than keeping any symlinks in the path given, and giving what was
     * found by following a symlink under the symlink's path. A symlink found inside is still listed
     * as the link itself (under its directory's real path), rather than as what it points to.
     * Either way, the paths use "/" as the separator, including on Windows. Defaults to false.
     *
     * @return array - the names of all the files/folders within the directory, in no particular order.
     *
     * @throws DirectoryDoesNotExistException - if there is no directory at $dir.
     *
     * @throws FilesystemException - if the directory can't be opened, e.g. because it can't be read,
     * or (with $recursive, unless $skipUnreadable is true) one of the subdirectories gone into
     * can't be, so the list would be incomplete.
     */
    public static function getDirContents(
        string $dir,
        bool $recursive   = true,
        bool $includePath = true,
        bool $onlyFiles   = true,
        bool $includeHiddenFilesAndFolders = true,
        bool $followSymlinks = false,
        bool $skipUnreadable = false,
        bool $resolveSymlinks = false
    ): array
    {
        # Throw rather than returning an empty list (with a warning), so that a missing or unreadable directory
        # can't be mistaken for an empty one.
        if (!is_dir($dir))
        {
            throw new DirectoryDoesNotExistException("There is no directory at {$dir}.");
        }

        # List from the path as given, made absolute, so the paths given back keep any symlinks in it. The real path
        # is only used to spot symlinks pointing back up.
        $realPath = realpath($dir);
        $startPath = $resolveSymlinks ? self::normalisePath($realPath) : self::absolutePathKeepingSymlinks($dir);
        $fileNames = [];

        # The directories still to look in, each with the real paths of the directories it is inside in this
        # listing, so that a symlink back up to one of them isn't gone into.
        $toList = [[$startPath, [$realPath]]];

        while (count($toList) > 0)
        {
            [$directory, $ancestors] = array_shift($toList);

            foreach (self::readListedDirectory($directory, $directory !== $startPath, $skipUnreadable) as $entry)
            {
                if ($includeHiddenFilesAndFolders || !str_starts_with($entry, "."))
                {
                    $entryPath = "{$directory}/{$entry}";
                    $isDirectory = is_dir($entryPath);

                    if (!$isDirectory || !$onlyFiles)
                    {
                        $fileNames[] = $includePath ? $entryPath : $entry;
                    }

                    if ($isDirectory && self::shouldGoInto($entryPath, $recursive, $followSymlinks, $ancestors))
                    {
                        $realEntryPath = realpath($entryPath);
                        $listFrom = $resolveSymlinks ? self::normalisePath($realEntryPath) : $entryPath;
                        $toList[] = [$listFrom, array_merge($ancestors, [$realEntryPath])];
                    }
                }
            }
        }

        return $fileNames;
    }


    /**
     * An alias for getDirContents(), for those who look for "list" (as with ls) rather than "get".
     * See getDirContents() for how it works.
     *
     * @param string $dir - the path to the directory you wish to find the contents of.
     *
     * @param bool $recursive - whether we go through into each subfolder and retrieve its contents.
     *
     * @param bool $includePath - whether we output the path to the entry such as '/folder/text.txt'
     * instead of just 'text.txt'.
     *
     * @param bool $onlyFiles - whether to leave the directories themselves out of the returned list
     *
     * @param bool $includeHiddenFilesAndFolders - if false, then this will not include hidden files
     * and folders (those starting with '.')
     *
     * @param bool $followSymlinks - with $recursive, whether to go into symlinks to directories too.
     * Defaults to false.
     *
     * @param bool $skipUnreadable - with $recursive, whether to leave out the contents of any
     * subdirectory that can't be read, rather than throwing. Defaults to false, so that an
     * incomplete list is never returned without the caller asking for one. The directory given is
     * always read, or this throws.
     *
     * @param bool $resolveSymlinks - whether to give the paths under their real paths (with
     * symlinks resolved), rather than keeping any symlinks in the path given, and giving what was
     * found by following a symlink under the symlink's path. A symlink found inside is still listed
     * as the link itself (under its directory's real path), rather than as what it points to.
     * Either way, the paths use "/" as the separator, including on Windows. Defaults to false.
     *
     * @return array - the names of all the files/folders within the directory, in no particular order.
     *
     * @throws DirectoryDoesNotExistException - if there is no directory at $dir.
     *
     * @throws FilesystemException - if the directory can't be opened, e.g. because it can't be read,
     * or (with $recursive, unless $skipUnreadable is true) one of the subdirectories gone into
     * can't be, so the list would be incomplete.
     */
    public static function listDirContents(
        string $dir,
        bool $recursive   = true,
        bool $includePath = true,
        bool $onlyFiles   = true,
        bool $includeHiddenFilesAndFolders = true,
        bool $followSymlinks = false,
        bool $skipUnreadable = false,
        bool $resolveSymlinks = false
    ): array
    {
        return self::getDirContents(
            $dir,
            $recursive,
            $includePath,
            $onlyFiles,
            $includeHiddenFilesAndFolders,
            $followSymlinks,
            $skipUnreadable,
            $resolveSymlinks
        );
    }

    /**
     * List the hidden files and folders in a directory: those whose own names start with ".", e.g. ".gitignore" or
     * ".cache". With $recursive, those in its subdirectories are listed too, but hidden folders aren't looked inside,
     * as listing a hidden folder already covers everything in it. E.g. to leave them all out of a zip, with
     * zipDir()'s $excludePaths.
     *
     * @param string $dir - the directory to look in.
     *
     * @param bool $recursive - whether to look in its subdirectories (other than hidden ones) too. Defaults to false.
     *
     * @return string[] - the absolute paths of the hidden files and folders, in no particular order. They keep any
     * symlinks in $dir, as getDirContents() does.
     *
     * @throws DirectoryDoesNotExistException - if there is no directory at $dir.
     * @throws FilesystemException - if a directory in it couldn't be read.
     */
    public static function listHiddenFilesAndFolders(string $dir, bool $recursive = false): array
    {
        # The directories to look in: $dir, and with $recursive, every directory below it that isn't hidden, or inside
        # a hidden one.
        $directories = [self::absolutePathKeepingSymlinks($dir)];

        if ($recursive)
        {
            $visibleEntries = self::getDirContents(
                $dir,
                recursive: true,
                onlyFiles: false,
                includeHiddenFilesAndFolders: false
            );

            foreach ($visibleEntries as $entry)
            {
                if (is_dir($entry) && !is_link($entry))
                {
                    $directories[] = $entry;
                }
            }
        }

        $hiddenPaths = [];

        foreach ($directories as $directory)
        {
            foreach (self::getDirContents($directory, recursive: false, onlyFiles: false) as $entry)
            {
                if (str_starts_with(basename($entry), "."))
                {
                    $hiddenPaths[] = $entry;
                }
            }
        }

        return $hiddenPaths;
    }


    /**
     * Wrapper around the mkdir that will only execute it if the directory doesn't already exist. By
     * default, the parent directory must already exist. Set $recursive to also create any missing
     * parent directories.
     *
     * @param string $dirPath - the path to the directory we wish to create
     *
     * @param string $perms - the permissions to set for the directory, as 3 or 4 octal digits,
     * optionally with a leading 0 or 0o, e.g. "0700", "755" or "0o755". Defaults to "0777", to
     * match PHP's own mkdir(). This relies on the umask to reduce it to what is appropriate for the
     * system, which in most cases (with the usual umask of 022) gives 0755. Pass a stricter value,
     * e.g. "0700", for a directory that must stay private whatever the umask is.
     *
     * @param bool $recursive - whether to also create any missing parent directories. Defaults to
     * false, so a mistyped path fails rather than creating a chain of unexpected directories. If
     * true, every directory created, including the parents, gets the same $perms, which may not be
     * what you want for the parents (e.g. a private "0700" directory inside parents that other
     * users need to get into).
     *
     * @param bool $overrideUmask - by default, as with PHP's mkdir(), $perms is reduced by the
     * umask (e.g. "0775" usually gives 0755). Set this to true to give every directory this call
     * creates (including any parents, if $recursive) exactly $perms instead. Directories that
     * already existed are never changed. Note that with the default $perms of "0777", this makes
     * the directory writable by everyone, so pass $perms as well.
     *
     * @return void
     *
     * @throws BadArgumentException - if $perms is not 3 or 4 octal digits, optionally with a
     * leading 0 or 0o.
     *
     * @throws FilesystemException - if the directory doesn't exist and could not be created, or
     * $overrideUmask is set and its permissions could not be set.
     */
    public static function mkdir(
        string $dirPath,
        string $perms = "0777",
        bool $recursive = false,
        bool $overrideUmask = false,
    ): void
    {
        try
        {
            $permsInt = self::permissionsStringToInt($perms);
        }
        catch (BadArgumentException $e)
        {
            throw new BadArgumentException(
                "mkdir: \$perms must be 3 or 4 octal digits, optionally with a leading 0 or 0o, e.g. \"0755\" or " .
                "\"0o755\", but is \"{$perms}\".",
                0,
                $e
            );
        }

        if (!is_dir($dirPath))
        {
            # Note which directories this call is about to create, deepest first, so that only those have their
            # permissions set exactly. Without $recursive, that can only be $dirPath itself.
            $directoriesToCreate = [];
            $path = rtrim($dirPath, '/');

            while (
                   !in_array($path, ['', '.', '/'], true)
                && !file_exists($path)
                && !is_link($path)
                && ($recursive || count($directoriesToCreate) === 0)
            )
            {
                $directoriesToCreate[] = $path;
                $path = dirname($path);
            }

            # Capture the warning to put its reason in the exception, rather than letting it through.
            $createDirectory = function () use ($dirPath, $permsInt, $recursive): bool {
                return mkdir($dirPath, $permsInt, $recursive);
            };

            $created = Core::runCapturingWarning($createDirectory, $error);
            $error ??= 'unknown error';

            # The is_dir() check is in case another process created the directory at the same time.
            if (!$created && !is_dir($dirPath))
            {
                throw new FilesystemException("Failed to create the directory {$dirPath}: {$error}");
            }

            if ($created && $overrideUmask)
            {
                foreach ($directoriesToCreate as $directory)
                {
                    if (!@chmod($directory, $permsInt))
                    {
                        throw new FilesystemException(
                            "Created {$directory}, but failed to set its permissions to {$perms}."
                        );
                    }
                }
            }
        }
    }


    /**
     * Copy a directory and everything in it to $destination, which mustn't exist yet. Everything is copied into a
     * private (0700) temporary directory next to $destination first, then renamed into place, so an interrupted or
     * failed copy never looks like a finished one, and leaves nothing at $destination, and nobody else can read the
     * files while their permissions are still being set.
     *
     * Each file and directory keeps its permissions exactly, whatever the umask (e.g. a 0600 private key stays 0600).
     * Symlinks inside are copied as symlinks, with the same targets, rather than followed, so nothing outside
     * $source is copied (a relative one leads to the same relative place from $destination). A file with several
     * names (hard links) becomes a separate copy for each. Anything that isn't a file, directory or symlink, such as a
     * named pipe or a socket, stops the copy. On Windows, which has no Unix permissions or owners, the copies are
     * given the permissions of the directory they're copied into, and belong to whoever made them.
     *
     * @param string $source - the directory to copy.
     *
     * @param string $destination - the path the copy should have. The directory it goes in must already exist. A
     * relative path is relative to the current working directory, as with PHP's own functions.
     *
     * @param PreserveOwnershipEnum $preserveOwnership - whether to give the copies the owner and group of what they
     * were copied from. Defaults to NO, which, like "cp --recursive", lets them belong to whoever runs this, as only
     * root can give a file to another user. YES throws if any owner or group can't be kept (and nothing is left at
     * $destination), and PREFERRED keeps what it can.
     *
     * @return void
     *
     * @throws BadArgumentException - if $source is a symlink, or $destination is empty, or $source itself or inside it.
     * @throws DirectoryDoesNotExistException - if there is no directory at $source, or $destination's parent.
     * @throws FileAlreadyExistsException - if something already exists at $destination.
     *
     * @throws FilesystemException - if anything couldn't be copied, or with YES, couldn't keep its owner and group.
     * Nothing is left at $destination if this happens.
     */
    public static function copyDir(
        string $source,
        string $destination,
        PreserveOwnershipEnum $preserveOwnership = PreserveOwnershipEnum::NO
    ): void
    {
        if ($destination === "")
        {
            throw new BadArgumentException("The destination to copy {$source} to can't be empty.");
        }

        if (is_link($source))
        {
            $help = "Pass the directory it points to, " . self::resolvePath($source) . ", to copy that";
            throw new BadArgumentException("{$source} is a symlink, not a directory. {$help}.");
        }

        if (!is_dir($source))
        {
            throw new DirectoryDoesNotExistException("There is no directory to copy at {$source}.");
        }

        $absoluteDestination = self::isAbsolutePath($destination) ? $destination : getcwd() . "/" . $destination;
        $parent = dirname($absoluteDestination);

        if (!is_dir($parent))
        {
            throw new DirectoryDoesNotExistException("The directory to copy {$source} into, {$parent}, doesn't exist.");
        }

        if (file_exists($absoluteDestination) || is_link($absoluteDestination))
        {
            $problem = "Can't copy {$source} to {$destination}";
            throw new FileAlreadyExistsException("{$problem}, as something is already there.");
        }

        if (self::isWithinDirectory($absoluteDestination, $source))
        {
            throw new BadArgumentException("Can't copy {$source} to {$destination}, which is inside it.");
        }

        $stagingDirectory = "{$parent}/" . self::randomName(".tmp-copy-");
        self::mkdir($stagingDirectory, "0700", false, true);

        try
        {
            $stagedCopy = "{$stagingDirectory}/copy";
            self::copyEntry($source, $stagedCopy, $preserveOwnership);

            if (!self::renameRetryingOnWindows($stagedCopy, $absoluteDestination, $warning))
            {
                $reason = $warning ?? "unknown error";
                $problem = "Failed to move the copy of {$source} into place at {$destination}";
                throw new FilesystemException("{$problem}: {$reason}");
            }
        }
        finally
        {
            self::removeQuietly($stagingDirectory);
        }
    }


    /**
     * Move (or rename) a directory and everything in it, updating the symlinks inside it so that
     * they keep pointing at the same things. This is a shortcut for Directory::move(), with the new
     * name taken from $destination, so see that for what is checked and how the symlinks are
     * updated. Unlike Directory, a relative path
     * here is relative to the current working directory, as with PHP's own functions.
     *
     * @param string $source - the directory to move.
     *
     * @param string $destination - the path it should have afterwards. Its parent must already
     * exist, and nothing may already exist at it.
     *
     * @param bool $overrideUmask - when moving to a different filesystem, where everything has to
     * be copied: whether to give the copies exactly the original permissions, rather than reducing
     * them by the umask (and stopping the move if that can't be done). On the same filesystem,
     * nothing is copied, so permissions are always kept exactly and this has no effect. Defaults to
     * false.
     *
     * @param PreserveOwnershipEnum $preserveOwnership - when moving to a different filesystem: how
     * hard to try to keep everything's owner and group. Defaults to YES, which stops the move if
     * they can't all be kept (see Directory::move()).
     *
     * @param MoveListenerInterface|null $listener - optionally, something to tell how the move is
     * going, e.g. to show progress while copying to another disk, which can also cancel it (see
     * MoveListenerInterface). Defaults to null.
     *
     * @param bool $resumable - when moving to a different filesystem: whether to keep a partial copy
     * if the move fails, is cancelled or is interrupted (e.g. a network filesystem dropping out,
     * or a timeout), so that moving it again carries on from there (see Directory::move()).
     * Defaults to false, which removes a partial copy.
     *
     * @return void
     *
     * @throws MoveCancelledException - if $listener cancelled the move.
     *
     * @throws BadArgumentException - if $source is a symlink, or $destination is empty or inside
     * $source.
     *
     * @throws DirectoryDoesNotExistException - if there is no directory at $source, or
     * $destination's parent doesn't exist.
     *
     * @throws FileAlreadyExistsException - if something already exists at $destination.
     *
     * @throws DirectoryNotMovableException - if anything would stop the move or the symlink updates.
     * getProblems() lists them. Nothing is moved if this happens.
     *
     * @throws FilesystemException - if the move or copy failed, or the original couldn't be deleted
     * after a copy to a different filesystem.
     */
    public static function moveDir(
        string $source,
        string $destination,
        bool $overrideUmask = false,
        PreserveOwnershipEnum $preserveOwnership = PreserveOwnershipEnum::YES,
        ?MoveListenerInterface $listener = null,
        bool $resumable = false
    ): void
    {
        $absoluteDestination = self::isAbsolutePath($destination) ? $destination : getcwd() . "/" . $destination;
        $directory = new Directory($source);
        $newParent = dirname($absoluteDestination);
        $newName = basename($absoluteDestination);
        $directory->move($newParent, false, $overrideUmask, $preserveOwnership, $listener, $resumable, $newName);
    }


    /**
     * Move (or rename) a file. This is a shortcut for File::move(), with the new name taken from
     * $destination, which explains what is checked: a directory is never replaced, a file is only
     * replaced with $overwriteExistingFile, and a symlink is moved as the link itself (a relative
     * one is recreated so that it still points at the same place). Unlike File, a relative path
     * here is relative to the current working directory, as with PHP's own functions.
     *
     * @param string $source - the file to move.
     *
     * @param string $destination - the path it should have afterwards. The directory it is in must
     * already exist.
     *
     * @param bool $overwriteExistingFile - whether to replace a file (or symlink) that already
     * exists at $destination. Defaults to false. A directory is never replaced.
     *
     * @param PreserveOwnershipEnum $preserveOwnership - when moving to a different filesystem: how
     * hard to try to keep the file's owner and group. Defaults to YES, which doesn't move it if they
     * can't be kept (see File::move()).
     *
     * @param MoveListenerInterface|null $listener - optionally, something to tell how the move is
     * going, which can also cancel it (see MoveListenerInterface). Defaults to null.
     *
     * @return void
     *
     * @throws MoveCancelledException - if $listener cancelled the move.
     * @throws BadArgumentException - if $destination is empty, or ends with a "/".
     * @throws FileDoesNotExistException - if there is no file at $source.
     * @throws DirectoryDoesNotExistException - if $destination's directory doesn't exist.
     *
     * @throws FileAlreadyExistsException - if there is a directory at $destination, there is a file
     * there and $overwriteExistingFile is false, or it is the same file as $source.
     *
     * @throws BadFilePermissionsException - with $preserveOwnership set to YES, if moving it to a
     * different filesystem couldn't keep its owner and group. Nothing is changed if this happens.
     *
     * @throws FilesystemException - if the file could not be moved.
     */
    public static function moveFile(
        string $source,
        string $destination,
        bool $overwriteExistingFile = false,
        PreserveOwnershipEnum $preserveOwnership = PreserveOwnershipEnum::YES,
        ?MoveListenerInterface $listener = null
    ): void
    {
        $absoluteDestination = self::isAbsolutePath($destination) ? $destination : getcwd() . "/" . $destination;
        $file = new File($source);
        $newDirectory = dirname($absoluteDestination);
        $newName = basename($absoluteDestination);
        $file->move($newDirectory, false, $overwriteExistingFile, $preserveOwnership, $listener, $newName);
    }


    /**
     * Deletes a directory even if it is not already empty. This resolves the
     *  issue with trying to use unlink on a non-empty dir.
     * By default, symlinks are never followed: a symlink inside the directory is removed without
     * touching what it points to, and if $dir is itself a symlink, this throws rather than guessing
     * whether the link or the folder it points to should be deleted. (To remove just the link, use
     * unlink().) With $followSymlinks, symlinks are followed instead, and what they point to is
     * deleted as well as the links: if $dir is a symlink, the directory it points to is deleted,
     * and then the link. A symlink inside to a directory has that directory deleted (following the
     * symlinks in it too) before the link, and one to a file has the file deleted before the link.
     * To avoid loops and deleting more than intended, a symlink that points "up" to a directory
     * that contains it (e.g. ".." or "/") is never followed, and only the link is removed, and
     * nothing is deleted twice, however many symlinks lead to it. Everything is checked before
     * anything is deleted (see emptyDir()), so if anything can't be deleted, nothing is. This
     * includes anything that would be deleted by following symlinks.
     *
     * @param string $dir - the path to the directory you wish to delete
     *
     * @param bool $followSymlinks - whether to follow symlinks, and delete what they point to as
     * well as the links. Defaults to false.
     *
     * @return void
     *
     * @throws BadArgumentException - if $dir is a symlink and $followSymlinks is false, or $dir is
     * a symlink to a directory that contains it (so following it would delete the link's own
     * parent).
     *
     * @throws DirectoryDoesNotExistException - if a directory does not exist at the path specified.
     *
     * @throws DirectoryNotDeletableException - if the checks find anything that can't be deleted,
     * including $dir itself (e.g. because its parent directory can't be written to). Its
     * getProblems() says what, and why, with paths starting with $dir made absolute, but keeping
     * any symlinks in it, apart from what it found by following symlinks. Nothing is deleted if this
     * happens. This extends BadFilePermissionsException.
     *
     * @throws FilesystemException - if deleting something still failed part way through, despite
     * the checks (see emptyDir()).
     */
    public static function deleteDir(string $dir, bool $followSymlinks = false): void
    {
        # Make it absolute, keeping any symlinks in it, so problems are reported with paths the caller recognises. This
        # also removes any trailing slash, as is_link() is false for "link/" (it checks what it points to).
        $dirPath = self::absolutePathKeepingSymlinks($dir);
        $isSymlink = is_link($dirPath);

        # Without this, deleting through a symlink would empty the real folder it points to, and then fail to remove
        # the link.
        if ($isSymlink && !$followSymlinks)
        {
            throw new BadArgumentException(
                "Cannot delete {$dir}, as it is a symlink. Use unlink() to remove the link itself, call this with " .
                "the path of the folder it points to, to delete that, or set \$followSymlinks to true to delete both."
            );
        }

        if (!is_dir($dir))
        {
            throw new DirectoryDoesNotExistException("There is no directory at {$dir}.");
        }

        $realDir = realpath($dir);

        if ($isSymlink && self::isWithinDirectory(realpath(dirname($dirPath)), $realDir))
        {
            throw new BadArgumentException(
                "Cannot delete {$dir}, as it is a symlink to {$realDir}, which contains the link itself, so " .
                "following it would delete the link's own parent directory."
            );
        }

        # Walked twice (see walkForDeletion()): once to check everything, and then to delete it.
        $walk = function (array $pass, array &$problems, array &$planned) use (
            $isSymlink,
            $realDir,
            $dirPath,
            $followSymlinks
        ): void {
            if ($isSymlink)
            {
                self::walkForDeletion($realDir, $realDir, true, $pass, $problems, $planned);
                self::handleForDeletion(FileDeletionOperationEnum::RMDIR, $realDir, $pass, $problems);
                self::handleForDeletion(FileDeletionOperationEnum::UNLINK, $dirPath, $pass, $problems);
            }
            else
            {
                self::walkForDeletion($dirPath, $realDir, $followSymlinks, $pass, $problems, $planned);
                self::handleForDeletion(FileDeletionOperationEnum::RMDIR, $dirPath, $pass, $problems);
            }
        };

        self::checkThenDelete($dir, $realDir, $walk);
    }


    /**
     * Deletes all files from a directory, but leaves the directory in place. If $dir is a symlink
     * to a directory, the contents of the directory it points to are deleted, and both the link and
     * that directory are left in place. Symlinks inside the directory are handled as in
     * deleteDir(): by default they are removed without touching what they point to, and with
     * $followSymlinks, what they point to is deleted as well (never following one that points "up"
     * to a directory containing it, or deleting anything twice). Everything is checked before
     * anything is deleted, so if anything can't be deleted, nothing is. A directory's contents can
     * only be deleted if it can be listed and written to, and in a "sticky" directory such as /tmp,
     * only things the current user owns (or that are in a directory they own) can be deleted. Some
     * causes of failure can't be seen beforehand, though, such as an immutable file, a read-only
     * filesystem, or another process changing the directory while it is being deleted. If one of
     * those happens, this throws a FilesystemException part way through, and some of the contents
     * will already have been deleted. Checking and then deleting walk through the directory twice, rather than
     * keeping a list of everything, so the memory used depends on the largest single directory in
     * it (whose names are read before they are deleted), not on how many things there are in all.
     *
     * @param string $dir - the path to the directory one wishes to empty, or a symlink to it.
     *
     * @param bool $followSymlinks - whether to follow symlinks inside the directory, and delete
     * what they point to as well as the links. Defaults to false.
     *
     * @return void
     *
     * @throws DirectoryDoesNotExistException - if a directory does not exist at the path specified.
     *
     * @throws DirectoryNotDeletableException - if the checks find anything that can't be deleted.
     * Its getProblems() says what, and why (stopping at 100), with paths starting with $dir made
     * absolute, but keeping any symlinks in it, as in deleteDir(). Nothing is deleted if this
     * happens. This extends BadFilePermissionsException.
     *
     * @throws FilesystemException - if deleting something still failed part way through, despite
     * the checks.
     */
    public static function emptyDir(string $dir, bool $followSymlinks = false): void
    {
        # is_dir() follows symlinks, so a symlink to a directory is emptied too, which is what it was asked to do.
        if (!is_dir($dir))
        {
            throw new DirectoryDoesNotExistException("There is no directory at {$dir}.");
        }

        # Plan with the path made absolute, keeping any symlinks in it (rather than the real path), so the problems are
        # reported in a form the caller will recognise, as in deleteDir(). The real path is only used to spot symlinks
        # pointing "up".
        $dirPath = self::absolutePathKeepingSymlinks($dir);
        $realDir = realpath($dir);

        $walk = function (array $pass, array &$problems, array &$planned) use (
            $dirPath,
            $realDir,
            $followSymlinks
        ): void {
            self::walkForDeletion($dirPath, $realDir, $followSymlinks, $pass, $problems, $planned);
        };

        self::checkThenDelete($dir, $realDir, $walk);
    }


    /**
     * Take an advisory lock on a file, waiting (for as long as it takes) until it can be had. To not wait, e.g. to
     * make sure only one copy of a script runs at once, use tryLockFile() instead, which returns false straight away
     * if something else has a lock that conflicts with it. It's advisory: it only stops other processes that also ask
     * for a lock (with lockFile() or tryLockFile(), or PHP's flock()), not anything else changing the file. The file
     * is created if it doesn't exist (and is never emptied). Release it with unlockFile().
     *
     * @param string $filePath - the path to the file to lock, e.g. "/var/run/app.lock".
     *
     * @param FileLockTypeEnum $type - an exclusive lock (the default), which only one process can have at once, or a
     * shared one, which several can have at once, but not while one has an exclusive lock.
     *
     * @return void
     *
     * @throws FilesystemException - if the file couldn't be opened, or locking it failed.
     */
    public static function lockFile(string $filePath, FileLockTypeEnum $type = FileLockTypeEnum::EXCLUSIVE): void
    {
        self::takeLock($filePath, $type, true);
    }


    /**
     * Take an advisory lock on a file if it can be had straight away, without waiting, e.g. to make sure only one copy
     * of a script runs at once. See lockFile().
     *
     * @param string $filePath - the path to the file to lock, e.g. "/var/run/app.lock".
     *
     * @param FileLockTypeEnum $type - an exclusive lock (the default), or a shared one.
     *
     * @return bool - true if this got the lock (so it's now held here, until unlockFile()), or false if it didn't, as
     * something else already holds a lock that conflicts with it.
     *
     * @throws FilesystemException - if the file couldn't be opened, or locking it failed for any other reason.
     */
    public static function tryLockFile(string $filePath, FileLockTypeEnum $type = FileLockTypeEnum::EXCLUSIVE): bool
    {
        return self::takeLock($filePath, $type, false);
    }


    /**
     * Unlock a file so that others may use it.
     * @param string $filePath - the full path to the file that we wish to unlock
     * @return void
     */
    public static function unlockFile(string $filePath): void
    {
        if (isset(self::$s_fileLocks[$filePath]))
        {
            fclose(self::$s_fileLocks[$filePath]);
            unset(self::$s_fileLocks[$filePath]);
        }
    }


    /**
     * Fetch the total size of a directory or file, including all its subdirectories. This is the
     * "apparent size" (the total of the sizes of the files in it, as du --bytes gives), rather than
     * the space taken up on disk, which is rounded up to the filesystem's block size. Symlinks
     * aren't followed (each counts as its own small size), a file with several hard links is only
     * counted once, and directories themselves count as nothing.
     * On Linux, this uses the du command, which is the fastest way. Elsewhere (e.g. macOS, whose du
     * can't give exact sizes, or Windows, which has no du), or if du isn't available (e.g. the
     * BusyBox version on Alpine), it adds the sizes up in PHP, which gives the same result.
     *
     * @param string $dirPath - the path to the directory (or file) we wish to get the size of.
     *
     * @param DataSizeUnitEnum $unit - optionally specify the unit to return the size in. Defaults
     * to bytes.
     *
     * @return float - the size of the directory and all its contents, in the specified unit. E.g.
     * 1.5 for 1536 bytes in KiB.
     *
     * @throws FileDoesNotExistException - if there is nothing at $dirPath.
     * @throws FilesystemException - if a directory in it couldn't be read.
     */
    public static function getDirSize(string $dirPath, DataSizeUnitEnum $unit = DataSizeUnitEnum::BYTES): float
    {
        if (!file_exists($dirPath) && !is_link($dirPath))
        {
            throw new FileDoesNotExistException("getDirSize: there is nothing at {$dirPath}.");
        }

        $bytes = match (PHP_OS_FAMILY) {
            "Linux" => self::getSizeWithDu($dirPath),
            default => self::addUpSize($dirPath),
        };

        return $unit->convertFromBytes($bytes);
    }


    /**
     * Fetch the size of a file. Unlike PHP's filesize(), this throws an exception rather than
     * returning false if it fails, and it always gets the file's current size, rather than one PHP
     * may have cached earlier in the script.
     *
     * @param string $filepath - the path to the file to get the size of.
     *
     * @param DataSizeUnitEnum $unit - optionally specify the unit to return the size in. Defaults
     * to bytes.
     *
     * @return float - the size of the file in the specified unit. E.g. 1.5 for a 1536 byte file in
     * KiB.
     *
     * @throws FileDoesNotExistException - if there is no file at $filepath, or it is a directory
     * (use getDirSize()).
     *
     * @throws FilesystemException - if the size of the file could not be determined.
     */
    public static function getFileSize(string $filepath, DataSizeUnitEnum $unit = DataSizeUnitEnum::BYTES): float
    {
        # PHP caches file information such as sizes, so clear it for this file, otherwise checking a file's size
        # before and after writing to it in the same script would give the old size.
        clearstatcache(true, $filepath);

        if (is_dir($filepath))
        {
            throw new FileDoesNotExistException(
                "{$filepath} is a directory, not a file. Please use getDirSize() to get the size of a directory."
            );
        }

        if (!is_file($filepath))
        {
            throw new FileDoesNotExistException("There is no file at {$filepath}.");
        }

        $numBytes = filesize($filepath);

        if ($numBytes === false)
        {
            throw new FilesystemException("Failed to get the size of {$filepath}.");
        }

        return $unit->convertFromBytes($numBytes);
    }


    /**
     * Fetch how much space is free on the filesystem (disk or partition) that a path is on, for this user to use.
     * Unlike PHP's disk_free_space(), this throws an exception with the reason rather than returning false, and takes
     * a file as well as a directory.
     *
     * @param string $path - a file or directory on the filesystem to check.
     *
     * @param DataSizeUnitEnum $unit - optionally specify the unit to return the space in. Defaults to bytes.
     *
     * @return float - the free space, in the specified unit, e.g. 1.5 for 1536 bytes in KiB.
     *
     * @throws FileDoesNotExistException - if there is nothing at $path.
     * @throws FilesystemException - if the free space could not be determined.
     */
    public static function getFreeDiskSpace(string $path, DataSizeUnitEnum $unit = DataSizeUnitEnum::BYTES): float
    {
        if (!file_exists($path))
        {
            throw new FileDoesNotExistException("getFreeDiskSpace: there is nothing at {$path}.");
        }

        $directory = is_dir($path) ? $path : dirname($path);

        $fetchFreeSpace = function () use ($directory): float|false {
            return disk_free_space($directory);
        };

        $freeBytes = Core::runCapturingWarning($fetchFreeSpace, $warning);

        if ($freeBytes === false)
        {
            $reason = $warning ?? "unknown error";
            throw new FilesystemException("Failed to get the free space on the filesystem {$path} is on: {$reason}");
        }

        return $unit->convertFromBytes((int)$freeBytes);
    }


    /**
     * Zip a directory and all of its contents into a zip file. By default, the zip contains a single
     * folder, named after $sourceFolder (e.g. zipping "/var/www/project" gives "project/..."),
     * however the path is written (relative, with a trailing slash, through a symlink etc.), so
     * extracting it gives that folder. With $includeFolder set to false, it contains just what is in
     * the folder instead, so extracting it puts those straight into the destination. Empty
     * subdirectories are included, so they are recreated when the zip is extracted.
     * If $sourceFolder is itself a symlink, the folder it points to is zipped, named after the
     * symlink. Symlinks inside it are stored in the zip as symlinks (which unzip() recreates), rather
     * than followed. Those that point somewhere inside the folder are stored relative to themselves,
     * so they still work wherever the zip is extracted. Those that point outside it are stored as
     * they are, unless $followSymlinks is set. A broken symlink (pointing at something that doesn't
     * exist) stops the zip being made, and no zip file is left behind, as it can't be recreated on
     * Windows, and isn't much use anywhere.
     *
     * @param string $sourceFolder - path to the folder we wish to zip up.
     *
     * @param string $dest - path and name to give the zipfile e.g. (/tmp/my_zip.zip)
     *
     * @param bool $deleteOnComplete - specify false if you want to keep the original uncompressed
     * files after they have been zipped. If $sourceFolder is a symlink, only the symlink is
     * deleted, and the folder it points to (and the files in it) are kept.
     *
     * @param bool $includeFolder - true (the default) to put the folder itself at the top of the zip,
     * so extracting it gives a folder of the same name in the destination. False to only zip what
     * is in it, so extracting it puts those straight into the destination.
     *
     * @param bool $followSymlinks - true to zip what symlinks pointing outside $sourceFolder point
     * to (their files, or their folders and everything in them), in place of the symlinks, so the
     * zip doesn't depend on anything outside it. Symlinks pointing inside $sourceFolder are still
     * stored as symlinks. Nothing outside $sourceFolder is deleted by $deleteOnComplete either way.
     *
     * @param ZipCompressionEnum|ZipCompressionEnumCollection $compression - how to compress the files: one method, or
     * several to try in order, using the first this PHP's zip extension can. Defaults to DEFLATE, which is what zips
     * normally use, and every zip tool can read. STORE stores them as they are, which is much quicker for files that
     * are already compressed (e.g. images, or .gz files), and makes the zip barely bigger. BZIP2, XZ and ZSTD
     * compress better, but depend on how PHP was built, and many tools can't read them.
     *
     * @param string[] $excludePaths - optionally, files and folders in $sourceFolder to leave out of the zip, either
     * absolute, or relative to $sourceFolder, e.g. [".gitignore", "cache"]. Leaving out a folder leaves out
     * everything in it. E.g. listHiddenFilesAndFolders() gives the hidden ones. They are still deleted by
     * $deleteOnComplete. Defaults to none.
     *
     * @return void
     *
     * @throws FileAlreadyExistsException - if there is already a file at $dest.
     * @throws DirectoryDoesNotExistException - if there is no folder at $sourceFolder.
     * @throws MissingExtensionException - if the zip extension isn't installed.
     *
     * @throws UnsupportedPlatformException - if this PHP's zip extension can't compress with $compression (or any of
     * them, for a collection). This is checked before the zip file is created.
     *
     * @throws DirectoryNotDeletableException - with $deleteOnComplete, if the zip was created, but
     * $sourceFolder can't be deleted. Nothing is deleted if this happens (see deleteDir()).
     *
     * @throws BadArgumentException - with $deleteOnComplete, if $sourceFolder was replaced by a
     * symlink while it was being zipped, so isn't deleted. Also if a path in $excludePaths isn't a
     * string, doesn't exist, isn't inside $sourceFolder, or is $sourceFolder itself, as it would
     * leave nothing out (or everything). This is checked before the zip file is created.
     *
     * @throws FilesystemException - if the zip file could not be created or written, a symlink
     * couldn't be read or is broken, or (with $followSymlinks) following a symlink would go round in
     * circles. No zip file is left behind if this happens.
     */
    public static function zipDir(
        string $sourceFolder,
        string $dest,
        bool $deleteOnComplete = true,
        bool $includeFolder = true,
        bool $followSymlinks = false,
        ZipCompressionEnum|ZipCompressionEnumCollection $compression = ZipCompressionEnum::DEFLATE,
        array $excludePaths = []
    ): void
    {
        if (!extension_loaded('zip') )
        {
            throw new MissingExtensionException("Your PHP does not have the zip extension.");
        }

        if (!is_dir($sourceFolder))
        {
            throw new DirectoryDoesNotExistException("Cannot zip {$sourceFolder}, as there is no folder there.");
        }

        if (file_exists($dest))
        {
            $msg =
                "A file already exists at {$dest}. We do not wish to risk overwriting data. " .
                "Please provide a destination filepath that doesn't already exist.";

            throw new FileAlreadyExistsException($msg);
        }

        # Which compression method to use, checked before the zip file is created, so it can't be left half made.
        $compressionMethod = ($compression instanceof ZipCompressionEnumCollection)
            ? $compression->getFirstSupported()->getZipArchiveMethod()
            : $compression->getZipArchiveMethod();

        # Checked before the zip file is created, so a mistake in them leaves nothing behind. Kept as keys, for quick
        # lookups while zipping.
        $excludedRelativePaths = self::getRelativePathsWithin("zipDir", "excludePaths", $sourceFolder, $excludePaths);
        $excludedPaths = array_fill_keys($excludedRelativePaths, true);

        $zip = new ZipArchive();
        $opened = $zip->open($dest, ZipArchive::CREATE);

        # open() returns true on success, but an error code (a non-zero int, which is truthy) on failure.
        if ($opened !== true)
        {
            throw new FilesystemException("Unable to create the zip file {$dest} (ZipArchive error code {$opened}).");
        }

        # Zip the real folder, so a symlink, a relative path or a trailing slash makes no difference to what is zipped.
        # Tidy it, as on Windows realpath() gives "\", and the paths in the zip are worked out from it with "/".
        $resolvedSourceFolder = self::normalisePath(realpath($sourceFolder));

        # Name the folder in the zip after the path we were given (e.g. a symlink's own name, rather than what it points
        # to), unless that has no name of its own, such as ".". Without $includeFolder, there's no folder at the top.
        $baseDir = "";

        if ($includeFolder)
        {
            $baseDir = basename(rtrim($sourceFolder, '/'));

            if ($baseDir === '' || $baseDir === '.' || $baseDir === '..')
            {
                $baseDir = basename($resolvedSourceFolder);
            }

            $zip->addEmptyDir($baseDir);
        }

        $root = [
            'source' => $resolvedSourceFolder,
            'zip' => $baseDir,
            'followSymlinks' => $followSymlinks,
            'excluded' => $excludedPaths,
        ];

        $brokenLinks = [];

        try
        {
            $ancestors = [$resolvedSourceFolder];
            self::addDirectoryToZip($zip, $resolvedSourceFolder, $baseDir, $root, $ancestors, $brokenLinks);

            # A broken symlink can't be recreated on Windows, and isn't much use anywhere, so don't zip one.
            if (count($brokenLinks) > 0)
            {
                throw new FilesystemException(
                    "Can't zip {$sourceFolder}, as it has broken symlinks (pointing at something that doesn't " .
                    "exist), so nothing was zipped:\n - " . implode("\n - ", array_slice($brokenLinks, 0, 20))
                );
            }

            # Nothing has been compressed yet (that happens when the zip is closed), so set how each entry will be.
            for ($index = 0; $index < $zip->numFiles; $index++)
            {
                if ($zip->setCompressionIndex($index, $compressionMethod) === false)
                {
                    $entryName = $zip->getNameIndex($index);
                    throw new FilesystemException("Failed to set how {$entryName} is compressed in {$dest}.");
                }
            }
        }
        catch (FilesystemException $e)
        {
            # Nothing is written until the zip is closed, so discard what was added, which leaves no zip file behind.
            # (Without this, the zip would be written as it is when the object is destroyed.)
            $zip->unchangeAll();
            $zip->close();
            throw $e;
        }

        # The files are only actually read and written into the zip when it is closed, so this is where most failures
        # show up (e.g. a file that can't be read, or the disk being full). This raises a warning as well as returning
        # false, so capture the warning to put its reason in the exception, rather than letting it through.
        $closeZip = function () use ($zip): bool {
            return $zip->close();
        };

        $closed = Core::runCapturingWarning($closeZip, $error);

        if ($closed === false)
        {
            # ZipArchive's own status says what went wrong too, if for some reason there was no warning.
            $reason = $error ?? $zip->getStatusString();
            throw new FilesystemException("Failed to write the zip file {$dest}: {$reason}");
        }

        if ($deleteOnComplete)
        {
            # Remove any trailing slash first, as is_link() is false for "link/" (it checks what it points to).
            $sourceLink = rtrim($sourceFolder, '/');

            if (is_link($sourceLink))
            {
                # Only remove the symlink itself, and keep the folder it points to. (deleteDir() refuses symlinks.)
                if (!self::unlinkFileOrSymlink($sourceLink))
                {
                    throw new FilesystemException("Zipped {$sourceFolder}, but failed to remove the symlink.");
                }
            }
            else
            {
                self::deleteDir($sourceFolder);
            }
        }
    }


    /**
     * Unzip a zip file and all of its contents into a directory. The directory (and any parent
     * directories) is created if it doesn't exist, once the zip has been opened successfully.
     * The zip is first extracted into a temporary directory (created with 0700 permissions, so other
     * users can't read it) on the same filesystem as the destination, so its contents can then be
     * moved into place instantly. That is in the system's temporary directory (e.g. /tmp) if it is on
     * the same filesystem, so nothing appears in the destination until it is complete. Otherwise it
     * is a hidden directory inside the destination. If extracting fails part way through, the
     * temporary directory is deleted (along with any directories this created), so nothing is left
     * behind. As with ZipArchive::extractTo(), existing files with the same names are replaced, and
     * existing directories are merged into. Anything that can't be (e.g. a file where the destination
     * has a directory, or an existing directory that can't be written to) is checked for before
     * anything is moved, and stops it.
     * Before anything is written, the size the zip's contents will be once extracted (as the zip
     * gives it) is checked against the free space where they'll go, so a zip that won't fit is
     * refused, rather than filling the disk part way through. A small zip can extract to something
     * far larger (a "zip bomb"), so for zips from users, also pass $maxExtractedBytes.
     * Symlinks stored in the zip (e.g. by zipDir()) are recreated as symlinks. Unless $trusted is
     * set, a zip with a symlink that points outside $destinationFolder (e.g. to "/etc/passwd", or
     * "../../x") is refused before anything is moved into place, as an untrusted zip could use one
     * to make later code read or write files outside it.
     * On Windows, PHP can only create a symlink whose target already exists, and can't create a
     * relative one, so there the symlinks are created last, once everything else is in place, as
     * absolute symlinks (so they break if the destination is moved later). A zip with a symlink
     * whose target won't exist (a broken symlink) is refused there, before anything is moved.
     * $convertSymlinksOnWindows replaces the symlinks that point inside the zip with copies of what
     * they point at instead, so nothing depends on where the destination is.
     *
     * @param string $sourceZip - zip file to unzip.
     *
     * @param string $destinationFolder - path to the folder we wish to unzip into.
     *
     * @param bool $deleteOnComplete - whether to delete the zip file once its contents have been
     * extracted. Defaults to true.
     *
     * @param bool $trusted - true to allow symlinks that point outside $destinationFolder. Only set
     * this for zips from a source you trust. Defaults to false.
     *
     * @param bool $convertSymlinksOnWindows - on Windows, true to replace each symlink that points
     * inside the zip with a copy of the file or folder it points at, rather than an absolute
     * symlink, e.g. if the destination will be moved afterwards. Copies take more space, and a
     * symlink to a folder above itself is refused, as copying it would never end. Symlinks pointing
     * outside the zip (only allowed with $trusted) are never copied. Has no effect elsewhere.
     * Defaults to false.
     *
     * @param int|null $maxExtractedBytes - optionally, the most the zip's contents may add up to once
     * extracted, in bytes, e.g. 1073741824 for 1 GiB. A zip that would extract to more is refused
     * before anything is written. Defaults to null, for no limit other than the free space.
     *
     * @return void
     *
     * @throws MissingExtensionException - if PHP's zip extension isn't installed.
     * @throws FileDoesNotExistException - if there is no file at $sourceZip.
     *
     * @throws BadArgumentException - if $destinationFolder exists, but isn't a directory, or
     * $maxExtractedBytes is negative.
     *
     * @throws ZipTooLargeException - if the zip would extract to more than $maxExtractedBytes.
     * @throws NotEnoughDiskSpaceException - if the zip's contents won't fit where they'd be extracted.
     *
     * @throws FilesystemException - if the zip file could not be opened or extracted, the destination
     * could not be created, the contents clash with what is already in the destination, it has a
     * symlink pointing outside the destination (without $trusted), or (with
     * $deleteOnComplete) the zip could not be deleted afterwards, in which case its contents have
     * already been extracted. Moving the extracted contents into place is checked first, so is very
     * unlikely to fail, but if it does, some will have been moved, and the message says where the
     * rest are.
     */
    public static function unzip(
        string $sourceZip,
        string $destinationFolder,
        bool $deleteOnComplete = true,
        bool $trusted = false,
        bool $convertSymlinksOnWindows = false,
        ?int $maxExtractedBytes = null
    ): void
    {
        if ($maxExtractedBytes !== null && $maxExtractedBytes < 0)
        {
            throw new BadArgumentException(
                "unzip: \$maxExtractedBytes can't be negative, but is {$maxExtractedBytes}. Use null for no limit."
            );
        }

        if (!extension_loaded('zip'))
        {
            throw new MissingExtensionException("Your PHP does not have the zip extension.");
        }

        if (!is_file($sourceZip))
        {
            throw new FileDoesNotExistException("There is no zip file at {$sourceZip}.");
        }

        if (file_exists($destinationFolder) && !is_dir($destinationFolder))
        {
            throw new BadArgumentException("Can't unzip into {$destinationFolder}, as it isn't a directory.");
        }

        $zip = new ZipArchive();
        $opened = $zip->open($sourceZip);

        # open() returns true on success, but an error code (a non-zero int, which is truthy) on failure.
        if ($opened !== true)
        {
            throw new FilesystemException("Unable to open zip file: {$sourceZip} (ZipArchive error code {$opened}).");
        }

        # Only create the destination now that the zip has opened, and it's known to fit. Note the top directory this
        # creates, so that everything it created can be removed again if extracting fails.
        $topCreatedDirectory = null;

        if (!is_dir($destinationFolder))
        {
            $topCreatedDirectory = rtrim($destinationFolder, "/");

            while (!is_dir(dirname($topCreatedDirectory)))
            {
                $topCreatedDirectory = dirname($topCreatedDirectory);
            }
        }

        # Check it will fit before writing anything, rather than filling the disk part way through, as a small zip can
        # extract to something far larger. It's extracted on the same filesystem as the destination (see below), so
        # the space is checked there, or if the destination doesn't exist yet, in the directory it will be created in.
        $extractedBytes = self::getZipExtractedSize($zip);

        if ($maxExtractedBytes !== null && $extractedBytes > $maxExtractedBytes)
        {
            $zip->close();
            throw new ZipTooLargeException($sourceZip, $extractedBytes, $maxExtractedBytes);
        }

        $spaceCheckDirectory = ($topCreatedDirectory === null) ? $destinationFolder : dirname($topCreatedDirectory);
        $freeBytes = (int)self::getFreeDiskSpace($spaceCheckDirectory);

        if ($extractedBytes > $freeBytes)
        {
            $zip->close();
            throw new NotEnoughDiskSpaceException($spaceCheckDirectory, $extractedBytes, $freeBytes);
        }

        if ($topCreatedDirectory !== null)
        {
            self::mkdir($destinationFolder, recursive: true);
        }

        # Extract into a temporary directory first, so a failure part way through leaves nothing behind. It must be
        # on the same filesystem as the destination, so the contents can then be moved into place with rename().
        # Prefer the system's temporary directory, so nothing appears in the destination until it is complete, and
        # otherwise use a hidden directory inside the destination itself.
        $systemTmpDirectory = sys_get_temp_dir();
        $realDestination = realpath($destinationFolder);

        $canUseSystemTmp = self::canWriteToDirectory($systemTmpDirectory);

        if ($canUseSystemTmp && self::isOnSameFilesystem($systemTmpDirectory, $realDestination))
        {
            $tmpDirectory = $systemTmpDirectory . "/" . self::randomName("tmp-unzip-");
        }
        else
        {
            # Hidden, as it is inside the destination until the contents are moved out of it.
            $tmpDirectory = $realDestination . "/" . self::randomName(".tmp-unzip-");
        }

        self::mkdir($tmpDirectory, "0700", overrideUmask: true);

        $extractZip = function () use ($zip, $tmpDirectory): bool {
            return $zip->extractTo($tmpDirectory);
        };

        # Capture the warnings, to put their reasons in the exceptions, rather than letting them through.
        $extracted = Core::runCapturingWarning($extractZip, $error);
        $statusIfFailed = $zip->getStatusString();
        $symlinkEntries = self::findZipSymlinkEntries($zip);
        $zip->close();
        $problems = [];

        $windowsLinks = [];

        # extractTo() writes each symlink as a file holding its target, so check those targets, and then turn them
        # into symlinks, before checking they can all be merged into the destination. On Windows, they are made once
        # everything else is in place instead (see planWindowsSymlinks()).
        if ($extracted)
        {
            $links = self::checkExtractedSymlinks($tmpDirectory, $realDestination, $symlinkEntries, $trusted);
            $problems = $links['problems'];
        }

        if ($extracted && count($problems) === 0 && PHP_OS_FAMILY === "Windows")
        {
            $copyLinks = $convertSymlinksOnWindows;
            $plan = self::planWindowsSymlinks($tmpDirectory, $realDestination, $links['targets'], $copyLinks);
            $problems = $plan['problems'];
            $windowsLinks = $plan['links'];
        }
        elseif ($extracted && count($problems) === 0)
        {
            $problems = self::recreateExtractedSymlinks($tmpDirectory, $links['targets']);
        }

        if ($extracted && count($problems) === 0)
        {
            $problems = self::findMergeProblems($tmpDirectory, $destinationFolder);
        }

        if (!$extracted || count($problems) > 0)
        {
            # Nothing has been moved into place yet, so remove everything this made. This is only a best effort, so
            # that a failure here doesn't hide the real reason, which is what gets thrown.
            $toRemove = array_filter([$tmpDirectory, $topCreatedDirectory]);
            $leftBehind = self::removeDirectoriesQuietly($toRemove);

            $reason = $extracted
                ? "of these problems:\n - " . implode("\n - ", array_slice($problems, 0, 20))
                : ($error ?? $statusIfFailed);

            $leftBehindText = (count($leftBehind) > 0)
                ? " (and couldn't remove what it made, so some is left in " . implode(" and ", $leftBehind) . ")"
                : "";

            throw new FilesystemException(
                "Unable to unzip {$sourceZip} into {$destinationFolder}, as {$reason}{$leftBehindText}"
            );
        }

        self::mergeDirectoryInto($tmpDirectory, $destinationFolder);

        # Suppress the warning: it is empty now, and if it can't be removed, the files are still all in place.
        @rmdir($tmpDirectory);
        self::createWindowsSymlinks($windowsLinks);

        if ($deleteOnComplete)
        {
            $deleteZip = function () use ($sourceZip): bool {
                return unlink($sourceZip);
            };

            if (!Core::runCapturingWarning($deleteZip, $error))
            {
                $error ??= 'unknown error';

                throw new FilesystemException(
                    "Extracted {$sourceZip} into {$destinationFolder}, but failed to delete the zip: {$error}"
                );
            }
        }
    }


    /**
     * Applies the user-defined callback function to each line of a file. This is inspired by
     * array_walk (http://php.net/manual/en/function.array-walk.php)
     *
     * @param string $filepath - path to the file to open and loop over.
     *
     * @param callable $callback - callback to execute on every line in the file.
     *
     * @return void
     *
     * @throws FilesystemException - if the file could not be opened.
     */
    public static function fileWalk(string $filepath, callable $callback): void
    {
        $handle = fopen($filepath, "r");

        if ($handle)
        {
            while (($line = fgets($handle)) !== false)
            {
                $callback($line);
            }

            fclose($handle);
        }
        else
        {
            throw new FilesystemException("fileWalk: Could not open file: " . $filepath);
        }
    }


    /**
     * Filters a file using the provided callback, in a memory efficient way so that it can process
     * very large files. This is inspired by array_filter
     * (http://php.net/manual/en/function.array-filter.php) The kept lines are written to a
     * temporary file first (see $useSystemTempDir), and only replace the file being written once
     * every line has been filtered, so a failure part way through (including the callback throwing)
     * leaves it untouched. An existing file keeps its owner and permissions (see
     * replaceWithFile()).
     *
     * @param string $inputFile - the path to the file to operate upon.
     *
     * @param callable $filterCallback - the callback to execute on every line in the file to
     * determine if kept or not. It must return true to keep the line. Don't forget that this will
     * include its line ending, so you may wish to use trim() before analysis.
     *
     * @param string|null $outputFilepath - optionally specify an output filepath to place the
     * filtered content into. If this is not specified (or is the same file as $inputFile), then the
     * existing file will be modified in-place. If the output file doesn't exist, it is created,
     * with the default permissions for a new file.
     *
     * @param UseSystemTempDirEnum $useSystemTempDir - where to write the new contents before they
     * replace the output file (see UseSystemTempDirEnum). Defaults to AUTO, which picks the fastest place
     * that will work, which can be a hidden, private file next to it for a moment. Pass ALWAYS to
     * keep it in the system's temporary directory, e.g. for a directory served to the public.
     *
     * @param PreserveOwnershipEnum $preserveOwnership - how hard to try to keep the output file's owner and
     * group when replacing it (see Filesystem::replaceWithFile()). Defaults to PREFERRED.
     *
     * @return void
     *
     * @throws FileDoesNotExistException - if there is no file at $inputFile.
     *
     * @throws BadFilePermissionsException - if $inputFile can't be read, or the file to write can't
     * be written (or created, for a new output file). This is checked before filtering.
     *
     * @throws FilesystemException - if the filtered content could not be written.
     */
    public static function fileFilter(
        string   $inputFile,
        callable $filterCallback,
        ?string  $outputFilepath = null,
        UseSystemTempDirEnum $useSystemTempDir = UseSystemTempDirEnum::AUTO,
        PreserveOwnershipEnum $preserveOwnership = PreserveOwnershipEnum::PREFERRED
    ): void
    {
        // If the output file already exists, it may be the input file under a different path (e.g. relative path or
        // symlink), so compare the resolved paths. If it doesn't exist yet, it can't be the input file.
        $isInPlace = (
               $outputFilepath === null
            || (file_exists($outputFilepath) && realpath($outputFilepath) === realpath($inputFile))
        );

        $targetFile = $isInPlace ? $inputFile : $outputFilepath;

        # Check everything before doing any work, so the callback isn't run over the whole file only to fail at the end.
        if (!is_file($inputFile))
        {
            throw new FileDoesNotExistException("There is no file at {$inputFile}.");
        }

        if (!is_readable($inputFile))
        {
            throw new BadFilePermissionsException("{$inputFile} can't be read, so it can't be filtered.");
        }

        if (file_exists($targetFile))
        {
            self::checkCanChangeFile($targetFile);
        }
        elseif (!self::canWriteToDirectory(dirname($targetFile)))
        {
            throw new BadFilePermissionsException(
                "{$targetFile} can't be created, as " . dirname($targetFile) . " can't be written to."
            );
        }

        # Suppress the warning, as we throw an exception instead.
        $inputHandle = @fopen($inputFile, "r");

        if ($inputHandle === false)
        {
            throw new FilesystemException("Failed to open {$inputFile} for reading.");
        }

        $tmpFilepath = null;
        $tmpHandle = false;

        try
        {
            $tmpFilepath = self::createReplacementFile($targetFile, $useSystemTempDir, $preserveOwnership);
            $tmpHandle = fopen($tmpFilepath, "w");

            if ($tmpHandle === false)
            {
                throw new FilesystemException("Failed to open a temporary file to filter {$inputFile} into.");
            }

            while (($line = fgets($inputHandle)) !== false)
            {
                if ($filterCallback($line) === true && fwrite($tmpHandle, $line) === false)
                {
                    throw new FilesystemException("Failed to write the filtered content to {$tmpFilepath}.");
                }
            }
        }
        catch (\Throwable $e)
        {
            # Nothing has been written to the target yet, so it is untouched, and the temporary file can go.
            fclose($inputHandle);

            if ($tmpHandle !== false)
            {
                fclose($tmpHandle);
            }

            if ($tmpFilepath !== null)
            {
                @unlink($tmpFilepath);
            }

            throw $e;
        }

        fclose($inputHandle);
        fclose($tmpHandle);

        # Create a new output file first, so it gets the default permissions for a new file, rather than the temporary
        # file's 0600.
        if (!file_exists($targetFile) && @touch($targetFile) === false)
        {
            @unlink($tmpFilepath);
            throw new FilesystemException("Failed to create {$targetFile}.");
        }

        self::replaceWithFile($targetFile, $tmpFilepath, $preserveOwnership);
    }


    /**
     * Check whether two paths are on the same filesystem (e.g. the same disk or partition), so that
     * something can be moved between them with rename(), rather than having to be copied. A path that
     * doesn't exist yet is checked using the nearest directory above it that does, as that is where it
     * would be created. Symlinks are followed, so a symlink is checked by what it points to.
     *
     * @param string $path1 - an absolute path.
     *
     * @param string $path2 - another absolute path.
     *
     * @return bool - true if they are on the same filesystem.
     *
     * @throws BadArgumentException - if either path isn't absolute.
     */
    public static function isOnSameFilesystem(string $path1, string $path2): bool
    {
        foreach ([$path1, $path2] as $path)
        {
            if (!self::isAbsolutePath($path))
            {
                throw new BadArgumentException("isOnSameFilesystem: {$path} must be an absolute path.");
            }
        }

        return self::filesystemDeviceOf($path1) === self::filesystemDeviceOf($path2);
    }


    /**
     * Check whether a path is on a tmpfs filesystem, which is held in memory rather than on disk
     * (e.g. /tmp on Debian 13, or /dev/shm). Writing to one is fast, but uses memory, and it is lost
     * when the system restarts. This reads /proc/mounts on Linux, and the output of the mount command
     * on macOS and BSD (macOS doesn't normally use tmpfs, but BSD does). Windows has no tmpfs, so this
     * is always false there. Symlinks are followed, so a symlink is checked by what it points to.
     *
     * @param string $path - the file or directory to check.
     *
     * @return bool - true if it is on a tmpfs.
     *
     * @throws FileDoesNotExistException - if there is nothing at $path.
     *
     * @throws UnsupportedPlatformException - on a system other than Linux, macOS, BSD or Windows, or
     * Linux without a readable /proc/mounts.
     *
     * @throws CommandFailedException - if the mount command failed (macOS and BSD).
     */
    public static function isTmpfs(string $path): bool
    {
        $realPath = realpath($path);

        if ($realPath === false)
        {
            throw new FileDoesNotExistException("isTmpfs: there is nothing at {$path}.");
        }

        $mounts = match (PHP_OS_FAMILY) {
            "Linux" => self::readLinuxMounts(),
            "Darwin", "BSD" => self::parseMountCommandOutput(Core::runCommand("mount")),
            "Windows" => [],
            default => throw new UnsupportedPlatformException("isTmpfs: unsupported OS " . PHP_OS_FAMILY),
        };

        return self::filesystemTypeAt($realPath, $mounts) === "tmpfs";
    }


    /**
     * Remove a symlink itself, leaving what it points to alone. On Windows, a symlink to a directory
     * has to be removed with rmdir() rather than unlink(), so this does whichever is needed, which
     * unlink() on its own doesn't.
     *
     * @param string $path - the symlink to remove. A trailing slash is ignored, as "link/" would
     * otherwise mean what it points to.
     *
     * @return void
     *
     * @throws BadArgumentException - if $path isn't a symlink, so that a real file or directory is
     * never removed by mistake.
     *
     * @throws FilesystemException - if the symlink couldn't be removed.
     */
    public static function removeSymlink(string $path): void
    {
        $linkPath = rtrim($path, "/\\");

        if (!is_link($linkPath))
        {
            throw new BadArgumentException("removeSymlink: {$path} isn't a symlink, so it isn't removed.");
        }

        if (!self::unlinkFileOrSymlink($linkPath))
        {
            throw new FilesystemException("Failed to remove the symlink {$path}.");
        }
    }

    /**
     * Point an existing symlink somewhere else, atomically: a new symlink is made, and renamed over the old one, so
     * anything using the link at that moment finds either the old target or the new one, never a mix of the two, or
     * nothing at all. E.g. keep each version of something in its own directory, point a "current" symlink at one, and
     * switch to the next with this, deleting the old one afterwards. Nothing is deleted by this.
     *
     * On Windows, PHP can't create a relative symlink, so the new one is given the absolute path of its target. Windows
     * can also refuse to rename a symlink over one to a directory (which counts as a directory there), in which case
     * the old one is removed first, and the new one renamed into its place, which is NOT atomic: for an instant, there
     * is no link.
     *
     * @param string $symlinkPath - the path to the existing symlink.
     *
     * @param string $newTarget - what it should point to instead, stored as it is given (apart from on Windows, see
     * above), so a relative one is relative to the link's directory, as for symlink(). It must exist, so the link
     * can't be left broken by a mistyped path.
     *
     * @param string|null $workDirectory - where to make the new symlink, before it's renamed over the old one. A
     * rename can't move anything to another filesystem, so it must be on the same filesystem as $symlinkPath.
     * Defaults to null, which uses the system's temporary directory if it is on the same filesystem as $symlinkPath,
     * and otherwise the directory $symlinkPath is in, where the new symlink appears for an instant, as a hidden
     * symlink.
     *
     * @return string - what the link pointed to before, as it was stored, e.g. so it can be deleted.
     *
     * @throws FileDoesNotExistException - if there's nothing at $symlinkPath, or nothing at $newTarget.
     *
     * @throws BadArgumentException - if $symlinkPath isn't a symlink, or $workDirectory isn't a directory that can be
     * written to, on the same filesystem as $symlinkPath.
     *
     * @throws FilesystemException - if the new symlink couldn't be made, or put in place, in which case the old link is
     * left as it was.
     */
    public static function updateSymlink(string $symlinkPath, string $newTarget, ?string $workDirectory = null): string
    {
        # Without a trailing slash, as "link/" would mean what it points to.
        $symlinkPath = rtrim($symlinkPath, "/");

        if (!is_link($symlinkPath) && !file_exists($symlinkPath))
        {
            throw new FileDoesNotExistException("updateSymlink: there is nothing at {$symlinkPath}.");
        }

        if (!is_link($symlinkPath))
        {
            throw new BadArgumentException(
                "updateSymlink: {$symlinkPath} isn't a symlink, so can't be pointed elsewhere."
            );
        }

        $linkDirectory = dirname($symlinkPath);
        $resolvedNewTarget = self::isAbsolutePath($newTarget) ? $newTarget : "{$linkDirectory}/{$newTarget}";

        if (!file_exists($resolvedNewTarget))
        {
            throw new FileDoesNotExistException(
                "updateSymlink: there is nothing at {$newTarget} (from {$linkDirectory}), so {$symlinkPath} would be " .
                "broken."
            );
        }

        $oldTarget = self::readLinkTarget($symlinkPath);
        $storedTarget = self::getCreatableLinkTarget($linkDirectory, $newTarget);
        $chosenWorkDirectory = self::getWorkDirectory("updateSymlink", $workDirectory, $linkDirectory);
        $tmpLink = "{$chosenWorkDirectory}/" . self::randomName(".tmp-link-");

        $makeTmpLink = function () use ($storedTarget, $tmpLink): bool {
            return symlink($storedTarget, $tmpLink);
        };

        if (Core::runCapturingWarning($makeTmpLink, $warning) !== true)
        {
            $reason = $warning ?? "unknown error";
            throw new FilesystemException("updateSymlink: failed to make the new symlink {$tmpLink}: {$reason}");
        }

        $renamed = self::renameRetryingOnWindows($tmpLink, $symlinkPath, $warning);

        if (!$renamed && PHP_OS_FAMILY === "Windows")
        {
            # Windows can refuse to rename over a symlink to a directory, as it counts as a directory there, so the
            # old one is removed first instead, which isn't atomic. It's put back if the new one can't then go there.
            if (!self::unlinkFileOrSymlink($symlinkPath))
            {
                self::unlinkFileOrSymlink($tmpLink);
                $reason = $warning ?? "unknown error";
                throw new FilesystemException("updateSymlink: failed to put the new symlink in place: {$reason}");
            }

            $renamed = self::renameRetryingOnWindows($tmpLink, $symlinkPath, $warning);

            if (!$renamed)
            {
                @symlink(self::getCreatableLinkTarget($linkDirectory, $oldTarget), $symlinkPath);
            }
        }

        if (!$renamed)
        {
            self::unlinkFileOrSymlink($tmpLink);
            $reason = $warning ?? "unknown error";
            throw new FilesystemException("updateSymlink: failed to put the new symlink in place: {$reason}");
        }

        clearstatcache(true, $symlinkPath);
        return $oldTarget;
    }

    /**
     * Replace a directory with another, e.g. with a new version of it: afterwards, $directory holds what $newDirectory
     * held, $newDirectory is gone (moved into place), and the old contents are deleted. Anything using $directory never
     * sees a mix of the old and new contents. Where Linux's "mv --exchange" is available (coreutils 9.5 or later, e.g.
     * Debian 13), the two are swapped in one atomic step. Elsewhere, the old directory is moved aside and the new one
     * moved into its place, leaving a few microseconds in between when there is nothing at $directory. To be atomic
     * everywhere, reach the directory through a symlink, and switch the symlink with updateSymlink().
     *
     * $directory keeps its permissions, and its owner and group as $preserveOwnership says. Anything in $keepPaths is
     * copied from the old directory into the new one before the swap, so it is there throughout, but anything written
     * to it between the copy and the swap is lost. Everything is checked before anything changes.
     *
     * On Windows, which has no Unix permissions or owners, they aren't copied, and a directory that anything has a file
     * open in (often antivirus or the search indexer, briefly) can't be renamed, so each rename is tried a few times
     * before giving up.
     *
     * @param string $directory - the directory to replace. It can't be a symlink (use updateSymlink() or
     * replaceSymlink()), or a mount point (e.g. a Docker volume), which can't be renamed.
     *
     * @param string $newDirectory - the directory to replace it with. If it is on another filesystem, it is first
     * moved into $workDirectory, by copying, which is the slow part.
     *
     * @param string[] $keepPaths - files and folders in $directory to keep, copied into the new directory at the same
     * place, either absolute or relative to $directory, e.g. [".gitignore", "config/local.php"]. Keeping a folder
     * keeps everything in it. Defaults to none.
     *
     * @param string|null $workDirectory - where to move the old directory while it is swapped out (and $newDirectory,
     * if it is on another filesystem). A rename can't move anything to another filesystem, so it must be on the same
     * one as $directory. Defaults to null, which uses the system's temporary directory if it is on the same
     * filesystem, and otherwise the directory $directory is in.
     *
     * @param PreserveOwnershipEnum $preserveOwnership - whether the new directory (and the kept copies) are given the
     * old owners and groups, as only root can give something to another user. PREFERRED (the default) keeps them where
     * it can. YES throws, before anything changes, if they can't be kept. NO doesn't try. The permissions are always
     * kept, whichever is chosen.
     *
     * @return void
     *
     * @throws DirectoryDoesNotExistException - if there is no directory at $directory or $newDirectory.
     *
     * @throws BadArgumentException - if $directory is a symlink or a mount point, $newDirectory is a symlink, either
     * is inside the other, $workDirectory isn't a directory that can be written to on the same filesystem (or is inside
     * either of them), or a path in $keepPaths isn't a string, doesn't exist, isn't inside $directory, or would clash
     * with something already in $newDirectory.
     *
     * @throws FilesystemException - if anything fails while preparing or swapping, in which case $directory is left as
     * it was, or if the old contents couldn't be deleted afterwards, in which case the new ones are in place, and the
     * message says where the old ones are.
     */
    public static function replaceDir(
        string $directory,
        string $newDirectory,
        array $keepPaths = [],
        ?string $workDirectory = null,
        PreserveOwnershipEnum $preserveOwnership = PreserveOwnershipEnum::PREFERRED
    ): void
    {
        $directory = rtrim($directory, "/");

        if (is_link($directory))
        {
            throw new BadArgumentException(
                "replaceDir: {$directory} is a symlink. Use updateSymlink() to point it at the new directory, or " .
                "replaceSymlink() to put the new directory in its place."
            );
        }

        if (!is_dir($directory))
        {
            throw new DirectoryDoesNotExistException("replaceDir: there is no directory at {$directory}.");
        }

        $realDirectory = self::normalisePath(realpath($directory));
        $realParent = self::normalisePath(realpath(dirname($realDirectory)));

        if (!self::isOnSameFilesystem($realDirectory, $realParent))
        {
            throw new BadArgumentException(
                "replaceDir: {$directory} is a mount point (e.g. a Docker volume), which can't be renamed, so can't " .
                "be replaced. Replace what's inside it instead, e.g. by keeping it in a directory of its own there, " .
                "reached through a symlink (see updateSymlink())."
            );
        }

        $realNewDirectory = self::checkNewDirectory("replaceDir", $newDirectory, $realDirectory);
        $chosenWorkDirectory = self::getWorkDirectory("replaceDir", $workDirectory, $realParent);
        self::checkWorkDirectoryIsOutside("replaceDir", $chosenWorkDirectory, $realDirectory, $realNewDirectory);
        $keptPaths = self::getRelativePathsWithin("replaceDir", "keepPaths", $directory, $keepPaths);
        self::checkKeptPathsAreFree("replaceDir", $keptPaths, $realNewDirectory);

        self::swapInNewDirectory(
            "replaceDir",
            $realDirectory,
            $realNewDirectory,
            $realDirectory,
            $keptPaths,
            $chosenWorkDirectory,
            $preserveOwnership,
            null
        );
    }


    /**
     * Replace a symlink with a directory, so that afterwards there is a real directory where the symlink was, holding
     * what $newDirectory held, and $newDirectory is gone (moved into place). What the symlink pointed to is left as it
     * was. Anything using the path never sees a mix of the two. Where Linux's "mv --exchange" is available (coreutils
     * 9.5 or later, e.g. Debian 13), the symlink and the directory are swapped in one atomic step. Elsewhere, the
     * symlink is removed and the directory moved into its place, leaving a few microseconds in between when there is
     * nothing there. To point the symlink somewhere else instead, use updateSymlink().
     *
     * The new directory is given the permissions of the directory the symlink pointed to, and its owner and group as
     * $preserveOwnership says. Anything in $keepPaths is copied from there into the new directory before the swap.
     * Everything is checked before anything changes. On Windows, this works as replaceDir() does there.
     *
     * @param string $symlinkPath - the path to the symlink to replace. If it is broken (points to nothing), it can
     * still be replaced, but only with no $keepPaths, and the new directory then keeps its own permissions, owner and
     * group, as there is nothing to take them from.
     *
     * @param string $newDirectory - the directory to put in its place. If it is on another filesystem, it is first
     * moved into $workDirectory, by copying, which is the slow part.
     *
     * @param string[] $keepPaths - files and folders in the directory the symlink points to, to copy into the new
     * directory at the same place, either absolute or relative to $symlinkPath, e.g. [".gitignore"]. Defaults to none.
     *
     * @param string|null $workDirectory - where to move $newDirectory first, if it is on another filesystem. It must be
     * on the same filesystem as $symlinkPath. Defaults to null, which uses the system's temporary directory if it is
     * on the same filesystem, and otherwise the directory $symlinkPath is in.
     *
     * @param PreserveOwnershipEnum $preserveOwnership - as for replaceDir(). Defaults to PREFERRED.
     *
     * @return void
     *
     * @throws FileDoesNotExistException - if there is nothing at $symlinkPath.
     * @throws DirectoryDoesNotExistException - if there is no directory at $newDirectory.
     *
     * @throws BadArgumentException - if $symlinkPath isn't a symlink (use replaceDir()), points to a file rather than
     * a directory, or is broken and $keepPaths isn't empty, or as for replaceDir() for the other parameters.
     *
     * @throws FilesystemException - if anything fails while preparing or swapping, in which case the symlink is left
     * as it was.
     */
    public static function replaceSymlink(
        string $symlinkPath,
        string $newDirectory,
        array $keepPaths = [],
        ?string $workDirectory = null,
        PreserveOwnershipEnum $preserveOwnership = PreserveOwnershipEnum::PREFERRED
    ): void
    {
        $symlinkPath = rtrim($symlinkPath, "/");

        if (!is_link($symlinkPath) && !file_exists($symlinkPath))
        {
            throw new FileDoesNotExistException("replaceSymlink: there is nothing at {$symlinkPath}.");
        }

        if (!is_link($symlinkPath))
        {
            throw new BadArgumentException(
                "replaceSymlink: {$symlinkPath} isn't a symlink. Use replaceDir() to replace a directory."
            );
        }

        $oldTarget = self::readLinkTarget($symlinkPath);
        $resolvedTarget = realpath($symlinkPath);
        $isBroken = ($resolvedTarget === false);

        if (!$isBroken && !is_dir($resolvedTarget))
        {
            throw new BadArgumentException(
                "replaceSymlink: {$symlinkPath} points to a file ({$oldTarget}), not a directory, so can't be " .
                "replaced with one."
            );
        }

        if ($isBroken && count($keepPaths) > 0)
        {
            throw new BadArgumentException(
                "replaceSymlink: {$symlinkPath} is broken (it points to {$oldTarget}, which doesn't exist), so there " .
                "is nothing to keep \$keepPaths from."
            );
        }

        $realTarget = $isBroken ? null : self::normalisePath($resolvedTarget);
        $realLinkParent = self::normalisePath(realpath(dirname($symlinkPath)));
        $realLinkPath = $realLinkParent . "/" . basename($symlinkPath);
        $realNewDirectory = self::checkNewDirectory("replaceSymlink", $newDirectory, $realTarget);
        $chosenWorkDirectory = self::getWorkDirectory("replaceSymlink", $workDirectory, $realLinkParent);
        self::checkWorkDirectoryIsOutside("replaceSymlink", $chosenWorkDirectory, $realTarget, $realNewDirectory);
        $keptPaths = [];

        if (!$isBroken)
        {
            $keptPaths = self::getRelativePathsWithin("replaceSymlink", "keepPaths", $symlinkPath, $keepPaths);
            self::checkKeptPathsAreFree("replaceSymlink", $keptPaths, $realNewDirectory);
        }

        self::swapInNewDirectory(
            "replaceSymlink",
            $realLinkPath,
            $realNewDirectory,
            $realTarget,
            $keptPaths,
            $chosenWorkDirectory,
            $preserveOwnership,
            $oldTarget
        );
    }


    /**
     * Converts a permissions string, such as "0755", into the int that PHP's mkdir() and chmod()
     * expect. Unlike octdec(), this throws for anything that isn't valid, rather than silently
     * ignoring invalid characters and giving the wrong permissions.
     *
     * @param string $permissions - 3 or 4 octal digits, optionally with a leading 0 or 0o, e.g.
     * "755", "0755", "0o755" or "1777".
     *
     * @return int - the permissions as an int, e.g. 493 (0755) for "0755".
     *
     * @throws BadArgumentException - if $permissions is not in one of the forms above.
     */
    public static function permissionsStringToInt(string $permissions): int
    {
        # E.g. an octal int like 0755 arrives here as the string "493", which octdec() would turn into 043.
        if (preg_match('/^(0o?)?[0-7]{3,4}$/D', $permissions) !== 1)
        {
            throw new BadArgumentException(
                "Invalid permissions string \"{$permissions}\". It must be 3 or 4 octal digits, optionally with a " .
                "leading 0 or 0o, e.g. \"0755\" or \"0o755\"."
            );
        }

        return octdec($permissions);
    }


    /**
     * Create a temporary directory. This will be a randomly named directory in the system's
     * temporary directory folder (usually /tmp), e.g. /tmp/tmp-1a2b3c4d5e6f7a8b. The
     * directory is always a new one made by this call, never one that already existed: mkdir()
     * fails if anything already exists at the path, so another process can't create it first. If
     * the random name is already taken, another is tried.
     *
     * @param string $mode - the permissions the new temporary directory will have, as for mkdir().
     * As with mkdir(), these are reduced by the umask, so e.g. the default "0777" usually gives
     * 0755.
     *
     * @param bool $overrideUmask - set to true to give the directory exactly $mode instead,
     * ignoring the umask. Note that with the default $mode of "0777", that makes it writable by
     * everyone.
     *
     * @param string $prefix - optionally, what the directory's name starts with, to show what it's
     * for, e.g. "build-". It can only have letters, digits, dots, dashes and underscores, so it
     * can't put the directory anywhere else. Defaults to "tmp-".
     *
     * @return string - the full path to the temporary directory, which is empty.
     *
     * @throws BadArgumentException - if $mode is not 3 or 4 octal digits, optionally with a leading
     * 0 or 0o, e.g. "755", "0755", "0o755" or "1777", or $prefix has anything else in it, or is
     * over 64 characters.
     *
     * @throws FilesystemException - if the temporary directory could not be created, e.g. because
     * the system's temporary directory can't be written to, or $overrideUmask is set and its
     * permissions could not be set.
     */
    public static function tmpDir(string $mode = "0777", bool $overrideUmask = false, string $prefix = "tmp-"): string
    {
        self::checkTmpPrefix("tmpDir", $prefix);

        try
        {
            $modeInt = self::permissionsStringToInt($mode);
        }
        catch (BadArgumentException $e)
        {
            throw new BadArgumentException(
                "tmpDir: \$mode must be 3 or 4 octal digits, optionally with a leading 0 or 0o, e.g. \"0755\" or " .
                "\"0o755\", but is \"{$mode}\".",
                0,
                $e
            );
        }

        $parentDir = sys_get_temp_dir();
        $maxAttempts = 10;
        $tmpDirPath = null;

        for ($attempt = 1; $attempt <= $maxAttempts && $tmpDirPath === null; $attempt++)
        {
            $path = "{$parentDir}/" . self::randomName($prefix);

            # Create the directory in one step, as mkdir() fails if anything already exists there, so a success means
            # it is a new directory of ours. Suppress the warning, as we throw an exception instead.
            if (@mkdir($path, $modeInt))
            {
                $tmpDirPath = $path;
            }
            elseif (!file_exists($path) && !is_link($path))
            {
                # It failed for a reason other than the name being taken, which another name won't fix.
                throw new FilesystemException(
                    "Failed to create a temporary directory in {$parentDir}, e.g. because it can't be written to."
                );
            }
        }

        if ($tmpDirPath === null)
        {
            throw new FilesystemException(
                "Failed to create a temporary directory in {$parentDir}, as {$maxAttempts} random names were all " .
                "already taken."
            );
        }

        if ($overrideUmask && !@chmod($tmpDirPath, $modeInt))
        {
            # Don't leave behind a directory with the wrong permissions.
            @rmdir($tmpDirPath);
            throw new FilesystemException("Created {$tmpDirPath}, but failed to set its permissions to {$mode}.");
        }

        return $tmpDirPath;
    }


    /**
     * Create a temporary file: a new, empty, randomly named file in the system's temporary directory (usually /tmp),
     * e.g. /tmp/tmp-1a2b3c4d5e6f7a8b. Unlike PHP's tempnam(), this throws an exception rather than returning false,
     * and never falls back to another directory. As with tempnam(), it is given its permissions exactly, whatever the
     * umask, and by default only this user can read or write it.
     * The file is always a new one made by this call, never one that already existed, so another process can't
     * create it first. Delete it when you're done with it.
     *
     * @param string $mode - the file's permissions, as 3 or 4 octal digits, optionally starting with 0 or 0o.
     * Defaults to "0600", so only this user can read or write it.
     *
     * @param bool $overrideUmask - whether to give the file exactly $mode, ignoring the umask, as tempnam() does.
     * Set to false to reduce $mode by the umask instead, as for most new files. Defaults to true.
     *
     * @param string $prefix - optionally, what the file's name starts with, to show what it's for, e.g.
     * "report-". It can only have letters, digits, dots, dashes and underscores, so it can't put the file
     * anywhere else. Defaults to "tmp-".
     *
     * @return string - the full path to the temporary file, which is empty.
     *
     * @throws BadArgumentException - if $mode isn't 3 or 4 octal digits, or $prefix has anything else in it, or is
     * over 64 characters.
     *
     * @throws FilesystemException - if the file could not be created, e.g. because the system's temporary
     * directory can't be written to, or its permissions could not be set.
     */
    public static function tmpFile(string $mode = "0600", bool $overrideUmask = true, string $prefix = "tmp-"): string
    {
        self::checkTmpPrefix("tmpFile", $prefix);

        try
        {
            $modeInt = self::permissionsStringToInt($mode);
        }
        catch (BadArgumentException $e)
        {
            throw new BadArgumentException(
                "tmpFile: \$mode must be 3 or 4 octal digits, optionally with a leading 0 or 0o, e.g. \"0600\" or " .
                "\"0o600\", but is \"{$mode}\".",
                0,
                $e
            );
        }

        $parentDir = sys_get_temp_dir();
        $maxAttempts = 10;
        $tmpFilePath = null;

        for ($attempt = 1; $attempt <= $maxAttempts && $tmpFilePath === null; $attempt++)
        {
            $path = "{$parentDir}/" . self::randomName($prefix);

            # The "x" mode only creates the file if nothing exists there, so a success means it is a new file of ours.
            $createFile = function () use ($path): mixed {
                return fopen($path, "x");
            };

            $handle = Core::runCapturingWarning($createFile, $warning);

            if ($handle !== false)
            {
                fclose($handle);
                $tmpFilePath = $path;
            }
            elseif (!file_exists($path) && !is_link($path))
            {
                # It failed for a reason other than the name being taken, which another name won't fix.
                $reason = $warning ?? "unknown error";
                throw new FilesystemException("Failed to create a temporary file in {$parentDir}: {$reason}");
            }
        }

        if ($tmpFilePath === null)
        {
            throw new FilesystemException(
                "Failed to create a temporary file in {$parentDir}, as {$maxAttempts} random names were all already " .
                "taken."
            );
        }

        # fopen() creates it with 0666 reduced by the umask, so give it exactly $mode, as tempnam() does, or $mode
        # reduced by the umask, if asked.
        $finalModeInt = $overrideUmask ? $modeInt : ($modeInt & ~umask());

        if (!@chmod($tmpFilePath, $finalModeInt))
        {
            # Don't leave behind a file with the wrong permissions.
            @unlink($tmpFilePath);
            throw new FilesystemException("Created {$tmpFilePath}, but failed to set its permissions to {$mode}.");
        }

        return $tmpFilePath;
    }


    /**
     * Download a file from the provided URL into a temporary file. This will use curl if it is
     * available, and if not, PHP's own HTTP support. Either way, the file is streamed to disk, rather
     * than held in memory. An HTTP error response (a status of 400 or above, such as 404 Not Found)
     * counts as a failed download, rather than downloading the error page.
     * Only http:// and https:// URLs are allowed, including any redirects, so this can't be used to
     * read local files (e.g. "file:///etc/passwd" or "/etc/passwd").
     * WARNING: if the URL comes from a user, check its host first. This can still reach anything the
     * server can, including services that are only meant to be reachable from inside the network
     * (e.g. http://127.0.0.1/, or a cloud provider's metadata service at http://169.254.169.254/).
     *
     * @param string $url - the http:// or https:// URL of the file to download.
     *
     * @return string - the full filepath to the downloaded file on the server.
     *
     * @throws BadArgumentException - if $url isn't an http:// or https:// URL.
     *
     * @throws FilesystemException - if the temporary file could not be created/written to, or the
     * download failed (including a redirect to anything other than http:// or https://). The
     * temporary file is removed if this happens.
     */
    public static function downloadFile(string $url): string
    {
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));

        if (!in_array($scheme, ["http", "https"], true))
        {
            throw new BadArgumentException("downloadFile: {$url} isn't an http:// or https:// URL.");
        }

        $downloadedFilepath = tempnam(sys_get_temp_dir(), "");

        if ($downloadedFilepath === false)
        {
            throw new FilesystemException("Failed to create a temporary file to download {$url} into.");
        }

        try
        {
            // use curl if installed. Faster and probably more memory efficient.
            if (function_exists('curl_version'))
            {
                $fp = fopen($downloadedFilepath, 'w+');

                if ($fp === false)
                {
                    throw new FilesystemException("Failed to open {$downloadedFilepath} for writing.");
                }

                $ch = curl_init(str_replace(" ", "%20", $url));
                curl_setopt($ch, CURLOPT_TIMEOUT, 50);
                curl_setopt($ch, CURLOPT_FILE, $fp);
                curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);

                # Only allow web URLs, including where a redirect goes, so a redirect can't point at a local file.
                curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
                curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);

                # Without this, curl treats an HTTP error such as a 404 as a success, and "downloads" the error page.
                # This also matches the file_get_contents() fallback below, which fails on these.
                curl_setopt($ch, CURLOPT_FAILONERROR, true);

                $downloaded = curl_exec($ch);
                $curlError = curl_error($ch);
                fclose($fp);

                if ($downloaded === false)
                {
                    throw new FilesystemException("Failed to download {$url}: {$curlError}");
                }
            }
            else
            {
                # PHP's HTTP wrapper only follows redirects to other http:// and https:// URLs. Capture the warning to
                # put its reason in the exception, rather than letting it through.
                $openUrl = function () use ($url) {
                    return fopen($url, "r");
                };

                $source = Core::runCapturingWarning($openUrl, $error);

                if ($source === false)
                {
                    $error ??= 'unknown error';
                    throw new FilesystemException("Failed to download {$url}: {$error}");
                }

                $destination = fopen($downloadedFilepath, "w");

                # Stream it to the file, rather than reading it all into memory first.
                $copied = ($destination !== false) && stream_copy_to_stream($source, $destination) !== false;
                fclose($source);

                if ($destination !== false)
                {
                    fclose($destination);
                }

                if (!$copied)
                {
                    throw new FilesystemException("Failed to write the downloaded content to {$downloadedFilepath}.");
                }
            }
        }
        catch (FilesystemException $e)
        {
            # Don't leave a partly downloaded (or empty) temporary file behind.
            @unlink($downloadedFilepath);
            throw $e;
        }

        return $downloadedFilepath;
    }


    /**
     * Get a file's type and permissions in the "-rw-r--r--" style that ls -l shows, rather than as
     * a number. The first letter is the type: "-" for a regular file, "d" for a directory, "l" for a
     * symlink, "c" or "b" for a character or block device, "p" for a named pipe, or "s" for a socket.
     * The setuid, setgid and sticky bits show as "s", "s" and "t" in place of the matching "x" (or
     * "S", "S" and "T" when that "x" isn't set), as ls -l shows them.
     * A symlink is reported as the link itself (e.g. "lrwxrwxrwx"), rather than what it points to,
     * as ls -l does, so this works for a broken symlink too.
     *
     * @param string $filepath - the path to the file, directory or symlink.
     *
     * @return string - the type and permissions, e.g. "-rw-r--r--" or "drwxr-xr-x".
     *
     * @throws FileDoesNotExistException - if there is nothing at $filepath.
     * @throws FilesystemException - if its details could not be read.
     */
    public static function fileperms(string $filepath): string
    {
        if (!file_exists($filepath) && !is_link($filepath))
        {
            throw new FileDoesNotExistException("There is nothing at {$filepath} to get the permissions of.");
        }

        # Use lstat() rather than fileperms(), so a symlink is reported as itself, rather than what it points to.
        $readDetails = function () use ($filepath): array|false {
            return lstat($filepath);
        };

        $details = Core::runCapturingWarning($readDetails, $error);

        if ($details === false)
        {
            $error ??= 'unknown error';
            throw new FilesystemException("Failed to read the permissions of {$filepath}: {$error}");
        }

        $mode = $details['mode'];

        $info = match ($mode & 0170000) {
            0140000 => 's',
            0120000 => 'l',
            0100000 => '-',
            0060000 => 'b',
            0040000 => 'd',
            0020000 => 'c',
            0010000 => 'p',
            default => '?',
        };

        # The owner's, group's and others' read, write and execute bits, each with the special bit (setuid, setgid or
        # sticky) that is shown in place of its execute bit.
        $permissionClasses = [
            [0400, 0200, 0100, 04000, 's'],
            [0040, 0020, 0010, 02000, 's'],
            [0004, 0002, 0001, 01000, 't'],
        ];

        foreach ($permissionClasses as [$readBit, $writeBit, $executeBit, $specialBit, $specialLetter])
        {
            $info .= ($mode & $readBit) ? 'r' : '-';
            $info .= ($mode & $writeBit) ? 'w' : '-';

            if ($mode & $specialBit)
            {
                $info .= ($mode & $executeBit) ? $specialLetter : strtoupper($specialLetter);
            }
            else
            {
                $info .= ($mode & $executeBit) ? 'x' : '-';
            }
        }

        return $info;
    }


    /**
     * Change the user that owns a file or directory. Unlike PHP's chown(), this throws an exception with the reason
     * rather than returning false, and a symlink is changed itself, rather than what it points to, so a symlink
     * can't be used to change the owner of something somewhere else (e.g. a link to /etc/shadow, when running as
     * root). Only root can give a file to another user.
     *
     * @param string $path - the file or directory.
     *
     * @param string|int $user - the user's name (e.g. "www-data") or ID.
     *
     * @param bool $followSymlinks - set to true to change what a symlink points to instead, as PHP's chown() does.
     * Defaults to false.
     *
     * @return void
     *
     * @throws FileDoesNotExistException - if there is nothing at $path, or with $followSymlinks, it's a broken symlink.
     * @throws UnsupportedPlatformException - on Windows, where PHP can't change a file's owner.
     * @throws FilesystemException - if it couldn't be changed, e.g. there's no such user, or it isn't allowed.
     */
    public static function chown(string $path, string|int $user, bool $followSymlinks = false): void
    {
        $changeOwner = function () use ($path, $user, $followSymlinks): bool {
            return ($followSymlinks || !is_link($path)) ? chown($path, $user) : lchown($path, $user);
        };

        self::changeOwnership("chown", $path, "user {$user}", $followSymlinks, $changeOwner);
    }


    /**
     * Change the group that owns a file or directory. Unlike PHP's chgrp(), this throws an exception with the reason
     * rather than returning false, and a symlink is changed itself, rather than what it points to, so a symlink
     * can't be used to change the group of something somewhere else. A file's owner can only give it to a group
     * they're in, unless they're root.
     *
     * @param string $path - the file or directory.
     *
     * @param string|int $group - the group's name (e.g. "www-data") or ID.
     *
     * @param bool $followSymlinks - set to true to change what a symlink points to instead, as PHP's chgrp() does.
     * Defaults to false.
     *
     * @return void
     *
     * @throws FileDoesNotExistException - if there is nothing at $path, or with $followSymlinks, it's a broken symlink.
     * @throws UnsupportedPlatformException - on Windows, where PHP can't change a file's group.
     * @throws FilesystemException - if it couldn't be changed, e.g. there's no such group, or it isn't allowed.
     */
    public static function chgrp(string $path, string|int $group, bool $followSymlinks = false): void
    {
        $changeGroup = function () use ($path, $group, $followSymlinks): bool {
            return ($followSymlinks || !is_link($path)) ? chgrp($path, $group) : lchgrp($path, $group);
        };

        self::changeOwnership("chgrp", $path, "group {$group}", $followSymlinks, $changeGroup);
    }


    /**
     * Fetch the file extension of a specified filename or file path. E.g. "csv" or "txt" This only
     * looks at the last part of a path, so dots in directory names are ignored (e.g.
     * "/var/v1.2/README" has no extension). The extension's case is kept as it is (e.g. "JPG"). A
     * dot at the start of a name only makes the file hidden, so a name like ".bashrc" has no
     * extension (unlike with PHP's pathinfo()), while ".myhiddenfile.txt" has the extension "txt".
     *
     * @param string $filename - the name of the file or the full file path
     *
     * @return string - the file extension, without the dot.
     *
     * @throws NoFileExtensionException - if there is no file extension, such as "README", "file.",
     * ".bashrc" or "dir/".
     */
    public static function getFileExtension(string $filename): string
    {
        # pathinfo() treats the dot that makes a file hidden as the start of an extension, so ".bashrc" would have the
        # extension "bashrc".
        $name = pathinfo($filename, PATHINFO_BASENAME);
        $isOnlyHidden = str_starts_with($name, ".") && substr_count($name, ".") === 1;
        $extension = $isOnlyHidden ? "" : pathinfo($filename, PATHINFO_EXTENSION);

        if ($extension === '')
        {
            throw new NoFileExtensionException("There is no file extension in \"{$filename}\".");
        }

        return $extension;
    }


    /**
     * Serve up a file to the user. This is particularly useful for CSV/PDF report downloads etc.
     *
     * @param string $filepath - the path to the file you wish to serve up as a download
     *
     * @param string $downloadFilename - the filename the browser should use for the file, e.g. if
     * the user saves it. This can contain any characters, including spaces, punctuation and
     * non-ASCII characters such as "résumé.pdf".
     *
     * @param ?string $mimetype - optionally manually specify the mimetype. Can be null to force not
     * setting mimetype on download. Defaults to "auto" which will have PHP try to dynamically
     * figure out the mimetype of the file.
     *
     * @param bool $asAttachment - specify whether the file should be downloaded as an attachment in
     * the browser (default), or set to false for the file to be "inline" so it just appears in the
     * webview rather than being downloaded. E.g. for a PDF, the PDF could just be shown in the
     * browser and not automatically downloaded, with the user choosing to download the file if they
     * wish
     *
     * @return void
     *
     * @throws FileDoesNotExistException - if there is no file at $filepath.
     * @throws BadFilePermissionsException - if the file exists but cannot be read.
     *
     * @throws FilesystemException - if the mimetype or size of the file could not be determined, or
     * the file could not be read. These are checked before any headers are sent, apart from the
     * file failing to be read.
     */
    public static function streamFileToBrowser(
        string $filepath,
        string $downloadFilename,
        ?string $mimetype="auto",
        bool $asAttachment=true
    ): void
    {
        # Check everything that could fail before sending any headers, so that a failure doesn't leave the browser with
        # a half-sent response.
        if (!is_file($filepath))
        {
            throw new FileDoesNotExistException("There is no file at {$filepath}.");
        }

        if (!is_readable($filepath))
        {
            throw new BadFilePermissionsException("The file at {$filepath} exists but cannot be read.");
        }

        if ($mimetype === "auto")
        {
            $mimetype = (new \finfo(FILEINFO_MIME))->file($filepath);

            if ($mimetype === false)
            {
                throw new FilesystemException("Failed to determine the mimetype of {$filepath}.");
            }
        }

        $fileSize = filesize($filepath);

        if ($fileSize === false)
        {
            throw new FilesystemException("Failed to determine the size of {$filepath}.");
        }

        if ($mimetype !== null)
        {
            header("Content-type: {$mimetype}");
        }

        header("Content-Length: {$fileSize}");
        header("Content-Disposition: " . self::buildContentDisposition($asAttachment, $downloadFilename));
        header("Pragma: no-cache");
        header("Expires: 0");

        if (readfile($filepath) === false)
        {
            throw new FilesystemException("Failed to read {$filepath} in order to send it to the browser.");
        }
    }


    /**
     * Returns whether the file specified contains only valid UTF-8 character encoding or not.
     *
     * @param string $filepath - the path to the file that we wish to check.
     *
     * @param int $chunkSize - the size of each chunk to check at a time. This is a balance between
     * memory and performance.
     *
     * @return bool - true if valid, false if it contains non-UTF-8 characters.
     *
     * @throws BadFilePermissionsException - if file exists but cannot be read.
     * @throws FileDoesNotExistException - if file does not exist.
     *
     * @throws FilesystemException - if something goes wrong with getting a file handle even though
     * file exists and can be read, or reading the file fails part way through.
     *
     * @throws BadArgumentException - if $chunkSize is less than 1.
     */
    public static function isValidUtf8File(string $filepath, int $chunkSize = 8192): bool
    {
        if ($chunkSize < 1)
        {
            throw new BadArgumentException("isValidUtf8File: \$chunkSize must be at least 1.");
        }

        if (!file_exists($filepath))
        {
            throw new FileDoesNotExistException($filepath . " does not exist.");
        }

        if (!is_readable($filepath))
        {
            throw new BadFilePermissionsException("The file exists but cannot be read: $filepath");
        }

        $handle = fopen($filepath, 'rb');

        if ($handle === false)
        {
            throw new FilesystemException("Failed to get file handle for: $filepath");
        }

        $isValid = true;
        $hasReachedEnd = false;

        # A character such as "é" is made of several bytes, so a chunk can end part way through one. Those bytes are
        # held back and checked along with the start of the next chunk, otherwise each half would look invalid.
        $unfinishedCharacter = '';

        while ($isValid && !$hasReachedEnd)
        {
            $chunk = fread($handle, $chunkSize);

            if ($chunk === false)
            {
                fclose($handle);
                throw new FilesystemException("Failed to read from {$filepath} part way through checking it.");
            }

            if ($chunk === '')
            {
                # We've reached the end of the file, so a character that was never finished really is invalid.
                $hasReachedEnd = true;
                $isValid = ($unfinishedCharacter === '');
            }
            else
            {
                $bytes = $unfinishedCharacter . $chunk;
                $unfinishedCharacter = self::getUnfinishedUtf8Character($bytes);
                $bytesToCheck = substr($bytes, 0, strlen($bytes) - strlen($unfinishedCharacter));
                $isValid = self::isValidUtf8($bytesToCheck);
            }
        }

        fclose($handle);
        return $isValid;
    }


    /**
     * Converts a file to UTF-8, if it isn't already. WARNING - this will overwrite/replace the
     * file!
     *
     * It is not possible to reliably detect which encoding a file is in, as in single-byte
     * encodings such as Windows-1252, Windows-1251 and ISO-8859-2 every byte is valid, and the same
     * byte means a different character in each (e.g. 0xE6 is "æ" in Windows-1252, but "ж" in
     * Windows-1251). So this only detects what can be detected reliably, and otherwise relies on
     * you telling it what encoding the file is in:
     *  1. If the file is already valid UTF-8, it is left untouched.
     *  2. If the file starts with a UTF-16 or UTF-32 byte order mark (BOM), it is converted from
     *     that encoding, and the BOM is removed. This overrides $sourceEncoding.
     *  3. Otherwise, the file is converted from $sourceEncoding.
     * The converted contents are written to a temporary file first (see $useSystemTempDir), and
     * only replace the original once complete, keeping its owner and permissions. See
     * replaceWithFile() for how, and what happens if that fails part way through.
     *
     * @param string $inputFilepath - the path to the file to convert.
     *
     * @param string $sourceEncoding - the encoding the file is in, if it is not UTF-8 and has no
     * BOM. This must be an encoding that the mbstring extension supports, e.g. "Windows-1252" (the
     * default, common for Western European text), "Windows-1251" (Cyrillic), "ISO-8859-2" (Central
     * European), "ISO-8859-15" (Western European with the euro sign) or "SJIS" (Japanese). Note
     * that mbstring does NOT support "Windows-1250".
     *
     * @param UseSystemTempDirEnum $useSystemTempDir - where to write the new contents before they
     * replace the file (see UseSystemTempDirEnum). Defaults to AUTO, which picks the fastest place
     * that will work, which can be a hidden, private file next to it for a moment. Pass ALWAYS to
     * keep it in the system's temporary directory, e.g. for a directory served to the public.
     *
     * @param PreserveOwnershipEnum $preserveOwnership - how hard to try to keep the file's owner and
     * group when replacing it (see Filesystem::replaceWithFile()). Defaults to PREFERRED.
     *
     * @return void
     *
     * @throws BadArgumentException - if $sourceEncoding is not an encoding that mbstring supports.
     *
     * @throws BadFilePermissionsException - if the file exists but can't be read, or needs
     * converting but can't be written.
     *
     * @throws FileDoesNotExistException - if input file does not exist.
     *
     * @throws MissingExtensionException - if missing the mbstring extension which is required for
     * this function.
     *
     * @throws FilesystemException - if the file is not valid in the encoding it is being converted
     * from, or anything else goes wrong that is not covered by the other specific exceptions.
     *
     * @throws DirectoryDoesNotExistException - if the directory the file is in disappears while it
     * is being converted.
     */
    public static function convertFileToUtf8(
        string $inputFilepath,
        string $sourceEncoding = 'Windows-1252',
        UseSystemTempDirEnum $useSystemTempDir = UseSystemTempDirEnum::AUTO,
        PreserveOwnershipEnum $preserveOwnership = PreserveOwnershipEnum::PREFERRED
    ): void
    {
        if (extension_loaded('mbstring') === FALSE)
        {
            throw new MissingExtensionException("The mbstring extension is not available.");
        }

        # Check the encoding is supported before doing anything, as mbstring throws a ValueError otherwise.
        try
        {
            mb_check_encoding('', $sourceEncoding);
        }
        catch (\ValueError $e)
        {
            throw new BadArgumentException(
                "convertFileToUtf8: \"{$sourceEncoding}\" is not an encoding that the mbstring extension supports.",
                0,
                $e
            );
        }

        if (!is_file($inputFilepath))
        {
            throw new FileDoesNotExistException("$inputFilepath file does not exist.");
        }

        if (!is_readable($inputFilepath))
        {
            throw new BadFilePermissionsException("$inputFilepath file exists but cannot be read.");
        }

        $content = file_get_contents($inputFilepath);

        if ($content === false)
        {
            throw new FilesystemException("Failed to read file: $inputFilepath");
        }

        if (self::isValidUtf8($content) === false)
        {
            # A byte order mark reliably tells us the encoding. Check the UTF-32 ones first, as the UTF-32LE BOM starts
            # with the same two bytes as the UTF-16LE one.
            $byteOrderMarks = [
                'UTF-32LE' => "\xFF\xFE\x00\x00",
                'UTF-32BE' => "\x00\x00\xFE\xFF",
                'UTF-16LE' => "\xFF\xFE",
                'UTF-16BE' => "\xFE\xFF",
            ];

            $encoding = $sourceEncoding;

            foreach ($byteOrderMarks as $bomEncoding => $byteOrderMark)
            {
                if ($encoding === $sourceEncoding && str_starts_with($content, $byteOrderMark))
                {
                    $encoding = $bomEncoding;
                    $content = substr($content, strlen($byteOrderMark));
                }
            }

            # For multi-byte encodings such as UTF-16, this catches a file that isn't really in that encoding. For
            # single-byte encodings such as Windows-1252, every byte is valid, so this can't catch the wrong encoding.
            if (mb_check_encoding($content, $encoding) === false)
            {
                throw new FilesystemException(
                    "$inputFilepath is not valid $encoding, so it cannot be converted from it."
                );
            }

            $converted = mb_convert_encoding($content, 'UTF-8', $encoding);
            self::replaceFileContents($inputFilepath, $converted, false, $useSystemTempDir, $preserveOwnership);
        }
    }


    /**
     * Check that a file can be changed in place (e.g. with replaceWithFile()), before any work is
     * done on it. Only the file itself needs to be readable and writable, not the directory it is
     * in, as the new contents are written back into the same file.
     *
     * @param string $filepath - the path of the file that will be changed.
     *
     * @return void
     *
     * @throws FileDoesNotExistException - if there is no file at $filepath.
     * @throws BadFilePermissionsException - if the file can't be both read and written.
     */
    public static function checkCanChangeFile(string $filepath): void
    {
        if (!is_file($filepath))
        {
            throw new FileDoesNotExistException("There is no file at {$filepath}.");
        }

        if (!is_readable($filepath) || !is_writable($filepath))
        {
            throw new BadFilePermissionsException("{$filepath} must be readable and writable for it to be changed.");
        }
    }


    /**
     * Create an empty temporary file to write a file's new contents to, before they replace the
     * original with replaceWithFile(). This is useful for rewriting a file a piece at a time (e.g.
     * row by row), without changing the original until the new contents are complete. tempnam()
     * creates it with 0600 permissions, so other users can't read the data while it is there.
     * It goes either in the system's temporary directory, or next to the original as a hidden file
     * (e.g. ".tmp-replace-AbC123"), as $useSystemTempDir says. replaceWithFile() renames it over the
     * original rather than copying it back where that is safe, which needs it to be on the same
     * filesystem (see replaceWithFile()).
     *
     * @param string $filepath - the path of the file it will replace (which needn't exist yet).
     *
     * @param UseSystemTempDirEnum $useSystemTempDir - where to put it (see UseSystemTempDirEnum).
     * Defaults to AUTO, which picks the fastest place that will work, which can be next to the
     * original. Pass ALWAYS to keep it in the system's temporary directory, e.g. if the original's
     * directory is served to the public (e.g. by a web server).
     *
     * @param PreserveOwnershipEnum $preserveOwnership - only used by AUTO: what will be passed to
     * replaceWithFile(), which decides whether it could rename the file over the original.
     *
     * @return string - the path of the temporary file.
     *
     * @throws DirectoryDoesNotExistException - if the directory $filepath is in doesn't exist.
     * @throws FilesystemException - if the temporary file could not be created.
     *
     * @throws BadArgumentException - never in practice: only if the system's temporary directory
     * weren't an absolute path.
     */
    public static function createReplacementFile(
        string $filepath,
        UseSystemTempDirEnum $useSystemTempDir = UseSystemTempDirEnum::AUTO,
        PreserveOwnershipEnum $preserveOwnership = PreserveOwnershipEnum::PREFERRED
    ): string
    {
        $directory = realpath(dirname($filepath));

        if ($directory === false || !is_dir($directory))
        {
            throw new DirectoryDoesNotExistException("There is no directory at " . dirname($filepath) . ".");
        }

        $useSystem = match ($useSystemTempDir) {
            UseSystemTempDirEnum::ALWAYS => true,
            UseSystemTempDirEnum::NEVER => false,
            UseSystemTempDirEnum::WHEN_SAME_FS => self::isOnSameFilesystem(sys_get_temp_dir(), $directory),
            UseSystemTempDirEnum::AUTO => self::shouldUseSystemTempDir($filepath, $preserveOwnership),
        };

        $tmpDirectory = $useSystem ? sys_get_temp_dir() : $directory;

        # Suppress the warning, as we throw an exception instead. tempnam() quietly falls back to the system's
        # temporary directory if it can't create the file where asked, so check it is where it should be.
        $tmpFilepath = @tempnam($tmpDirectory, $useSystem ? "tmp-replace-" : ".tmp-replace-");
        $isWhereAsked = ($tmpFilepath !== false) && (realpath(dirname($tmpFilepath)) === realpath($tmpDirectory));

        if (!$isWhereAsked)
        {
            if ($tmpFilepath !== false)
            {
                @unlink($tmpFilepath);
            }

            throw new FilesystemException("Failed to create a temporary file in {$tmpDirectory}.");
        }

        return $tmpFilepath;
    }


    /**
     * Replace a file's contents with those of a file made by createReplacementFile(), then delete
     * that file.
     * Where it is safe to, this renames the temporary file over the original, which is instant and
     * atomic. That is only when the temporary file is on the same filesystem as the original (next
     * to it, or in the system's temporary directory if that is on the same filesystem), the
     * original is a regular file (not a symlink) with no other hard links, its directory can be
     * written to, and its owner and group can be kept (which needs root, unless the original already
     * belongs to whoever is running this). The renamed file gets the original's permissions, but
     * not any ACLs or extended attributes it had. One renamed in from another directory also doesn't
     * get the original directory's default ACLs, which only apply to files created in it. So when
     * SELinux is enabled, only a temporary file next to the original is renamed, as one from the
     * system's temporary directory would keep that directory's SELinux label (e.g. tmp_t), which
     * can stop services reading it.
     * Otherwise, the new contents are copied into the original in place, so it keeps its
     * permissions, owner, ACLs, extended attributes and any links to it, and only the file (not its
     * directory) needs to be writable. This isn't atomic: if it fails part way through (e.g. the
     * disk fills up), the original may be left half-written. The temporary file is kept in that
     * case, and its path is given in the exception, so that the new contents aren't lost.
     *
     * @param string $filepath - the path of the file to replace the contents of.
     *
     * @param string $tmpFilepath - the path of the temporary file with the new contents. It must
     * already be closed.
     *
     * @param PreserveOwnershipEnum $preserveOwnership - how hard to try to keep the file's owner and
     * group (see PreserveOwnershipEnum). With NO, the file is renamed whenever it can be, even if it
     * then belongs to whoever is running this. With PREFERRED (the default) or YES, it is only
     * renamed if the owner and group can be kept (as root, or if it already belongs to whoever is
     * running this), and otherwise copied back, which is slower for a large file. Copying back
     * always keeps them, so YES never has to throw here, and behaves the same as PREFERRED.
     *
     * @return void
     *
     * @throws FilesystemException - if the contents could not be copied across.
     *
     * @throws BadArgumentException - never in practice: only if the system's temporary directory
     * weren't an absolute path.
     */
    public static function replaceWithFile(
        string $filepath,
        string $tmpFilepath,
        PreserveOwnershipEnum $preserveOwnership = PreserveOwnershipEnum::PREFERRED
    ): void
    {
        $renamed = (
               self::canReplaceByRenaming($filepath, $tmpFilepath)
            && self::replaceByRenaming($filepath, $tmpFilepath, $preserveOwnership)
        );

        if (!$renamed)
        {
            self::replaceByCopying($filepath, $tmpFilepath);
        }
    }


    /**
     * Replace the contents of an existing file, as a safer file_put_contents(). The new contents are
     * written to a temporary file first, and only replace the original once they are all written, so
     * a failure part way through (e.g. the disk filling up) leaves the original as it was. The file
     * keeps its owner and permissions, and where it can be renamed into place (see replaceWithFile()),
     * the change is atomic, so nothing reading the file ever sees half of the new contents.
     * Unlike file_put_contents(), this doesn't create a file that doesn't exist by default, so a
     * mistyped path is an error rather than a new file. Pass true as $createIfMissing to create it,
     * in the same safe way, e.g. for a file that's saved for the first time.
     *
     * @param string $filepath - the path to the file to replace the contents of.
     *
     * @param string|array<string> $contents - the new contents, as a string, or (like
     * file_put_contents()) an array of strings, which are joined together as they are, with nothing
     * added between them. So each line in an array needs its own line ending, as the lines from
     * file() have.
     *
     * @param bool $createIfMissing - what to do if there's no file at $filepath: throw (false, the
     * default), or create it (true), with the new contents written to a temporary file next to it
     * and renamed into place, so it's never seen half written. A new file gets the permissions
     * file_put_contents() would give it (0666, less the umask). Its temporary file always goes next
     * to it, rather than in the system's temporary directory, unless $useSystemTempDir is ALWAYS and
     * that's on the same filesystem, as it couldn't be renamed into place from another.
     *
     * @param UseSystemTempDirEnum $useSystemTempDir - where to write the new contents first (see
     * UseSystemTempDirEnum). Defaults to AUTO, which picks the fastest place that will work, which
     * can be a hidden, private file next to it for a moment. Pass ALWAYS to keep it in the system's
     * temporary directory, e.g. for a directory served to the public.
     *
     * @param PreserveOwnershipEnum $preserveOwnership - how hard to try to keep the file's owner and
     * group (see replaceWithFile()). Defaults to PREFERRED.
     *
     * @return void
     *
     * @throws BadArgumentException - if $contents is an array with something other than a string in
     * it.
     *
     * @throws FileDoesNotExistException - if there is no file at $filepath, and $createIfMissing is false.
     * @throws BadFilePermissionsException - if the file can't be both read and written.
     *
     * @throws FilesystemException - if the new contents could not be written. See replaceWithFile()
     * for what happens if this fails part way through copying them into the original.
     *
     * @throws DirectoryDoesNotExistException - if the directory $filepath is in doesn't exist.
     */
    public static function replaceFileContents(
        string $filepath,
        string|array $contents,
        bool $createIfMissing = false,
        UseSystemTempDirEnum $useSystemTempDir = UseSystemTempDirEnum::AUTO,
        PreserveOwnershipEnum $preserveOwnership = PreserveOwnershipEnum::PREFERRED
    ): void
    {
        $isString = function (mixed $line): bool {
            return is_string($line);
        };

        if (is_array($contents) && count(array_filter($contents, $isString)) !== count($contents))
        {
            throw new BadArgumentException("replaceFileContents: every item in \$contents must be a string.");
        }

        $joinedContents = is_array($contents) ? implode("", $contents) : $contents;

        if ($createIfMissing && !file_exists($filepath) && !is_link($filepath))
        {
            self::createFileAtomically($filepath, $joinedContents, $useSystemTempDir);
        }
        else
        {
            self::checkCanChangeFile($filepath);
            $tmpFilepath = self::createReplacementFile($filepath, $useSystemTempDir, $preserveOwnership);

            # Nothing has been copied into the original yet, so if this fails it is untouched, and the temporary file
            # can go.
            if (@file_put_contents($tmpFilepath, $joinedContents) !== strlen($joinedContents))
            {
                @unlink($tmpFilepath);
                throw new FilesystemException("Failed to write the new contents of {$filepath} to a temporary file.");
            }

            self::replaceWithFile($filepath, $tmpFilepath, $preserveOwnership);
        }
    }


    /**
     * Check whether moving a file or directory from one path to another only changes the case of its
     * name (e.g. "report.txt" to "Report.txt"), on a filesystem that ignores case (e.g. Windows, or
     * macOS by default), where the new path is just another way to write the current one. Such a
     * rename looks like a move onto something that already exists, as the new path already "exists",
     * so code checking for that needs to allow it. On a case-sensitive filesystem (e.g. Linux), the
     * two are different names, so this is false.
     *
     * @param string $currentPath - the path of the existing file or directory.
     *
     * @param string $newPath - the path it is being renamed to.
     *
     * @return bool - true if only the case of the name changes, and they are the same thing.
     *
     * @throws FilesystemException - if the directory $newPath is in can't be read.
     */
    public static function isCaseOnlyRename(string $currentPath, string $newPath): bool
    {
        $currentName = basename($currentPath);
        $newName = basename($newPath);
        $currentDetails = @lstat($currentPath);
        $newDetails = @lstat($newPath);

        # It is the same thing under the new name, but the directory doesn't list the new name exactly, as a
        # case-sensitive one would for a second hard link that only differs by case.
        $isCaseOnly = (
               $currentName !== $newName
            && strcasecmp($currentName, $newName) === 0
            && realpath(dirname($currentPath)) === realpath(dirname($newPath))
            && $currentDetails !== false
            && $newDetails !== false
            && $currentDetails['dev'] === $newDetails['dev']
            && $currentDetails['ino'] === $newDetails['ino']
            && !in_array($newName, self::readDirectoryEntries(dirname($newPath)), true)
        );

        return $isCaseOnly;
    }


    /**
     * Tidy a path from the path alone (without checking the filesystem): remove "." parts, apply
     * ".." parts, and remove repeated or trailing slashes, e.g. "/a/./b/../c/" gives "/a/c". An
     * absolute path stays absolute, and a ".." at its root is dropped (as "/.." is "/"). A relative
     * path stays relative, keeping any ".." parts that go above where it starts, e.g. "a/../../b"
     * gives "../b", and one that comes to nothing gives ".". On Windows, "\" is a separator too,
     * and is turned into "/" (which Windows also accepts), so that paths from realpath() and ones
     * built with "/" come out the same, e.g. "C:\a\..\b" gives "C:/b". Elsewhere, only "/" is.
     * As the filesystem isn't checked, ".." after a symlink goes up from the link's own location,
     * which isn't where the system would go (see resolvePath()).
     *
     * @param string $path - the path to tidy.
     *
     * @return string - the tidied path.
     */
    public static function normalisePath(string $path): string
    {
        $isWindows = PHP_OS_FAMILY === "Windows";
        $path = $isWindows ? str_replace("\\", "/", $path) : $path;

        # Keep a Windows drive (e.g. "C:"), or the extra "/" of a UNC path ("//server/share"), in front of the rest.
        $prefix = "";

        if ($isWindows && preg_match('#^[A-Za-z]:/#', $path) === 1)
        {
            $prefix = substr($path, 0, 2);
            $path = substr($path, 2);
        }
        elseif ($isWindows && str_starts_with($path, "//"))
        {
            $prefix = "/";
            $path = substr($path, 1);
        }

        $isAbsolute = str_starts_with($path, "/");
        $parts = [];

        foreach (explode("/", $path) as $part)
        {
            $canGoUp = count($parts) > 0 && end($parts) !== "..";

            if ($part === ".." && $canGoUp)
            {
                array_pop($parts);
            }
            elseif ($part === ".." && !$isAbsolute)
            {
                $parts[] = "..";
            }
            elseif ($part !== "" && $part !== "." && $part !== "..")
            {
                $parts[] = $part;
            }
        }

        $joined = implode("/", $parts);
        $tidied = $isAbsolute ? "/{$joined}" : (($joined === "") ? "." : $joined);
        return $prefix . $tidied;
    }


    /**
     * Build the relative path from one directory to a path, e.g. from "/srv/a/b" to "/srv/c/d.txt"
     * gives "../../c/d.txt". Both can instead be relative, as long as they are relative to the same
     * place (e.g. paths inside a zip file): from "project/a" to "project/b.txt" gives "../b.txt".
     * Only the paths are used, without checking the filesystem.
     *
     * @param string $fromDirectory - the directory to start from.
     *
     * @param string $toPath - the path to get to.
     *
     * @return string - the relative path, or "." if they are the same.
     *
     * @throws BadArgumentException - if one path is absolute and the other isn't, or a relative
     * $fromDirectory goes above where it starts (e.g. "../a"), so the way back down isn't known.
     */
    public static function relativePathBetween(string $fromDirectory, string $toPath): string
    {
        $normalisedFrom = self::normalisePath($fromDirectory);

        if (self::isAbsolutePath($fromDirectory) !== self::isAbsolutePath($toPath))
        {
            throw new BadArgumentException(
                "relativePathBetween: {$fromDirectory} and {$toPath} must both be absolute, or both be relative."
            );
        }

        if ($normalisedFrom === ".." || str_starts_with($normalisedFrom, "../"))
        {
            throw new BadArgumentException(
                "relativePathBetween: {$fromDirectory} goes above where it starts, so the way back down isn't known."
            );
        }

        $isPart = function (string $part): bool {
            return $part !== "" && $part !== ".";
        };

        $fromParts = array_values(array_filter(explode("/", $normalisedFrom), $isPart));
        $toParts = array_values(array_filter(explode("/", self::normalisePath($toPath)), $isPart));
        $commonCount = 0;

        while (
               $commonCount < count($fromParts)
            && $commonCount < count($toParts)
            && $fromParts[$commonCount] === $toParts[$commonCount]
        )
        {
            $commonCount++;
        }

        $upParts = array_fill(0, count($fromParts) - $commonCount, "..");
        $relativeParts = array_merge($upParts, array_slice($toParts, $commonCount));

        return (count($relativeParts) === 0) ? "." : implode("/", $relativeParts);
    }


    /**
     * Check whether a path is a directory, or is inside it. By default, symlinks in both paths are
     * followed first (see resolvePath()), so this answers where they really lead: e.g. with
     * "/srv/link" pointing at "/data", "/srv/link/file" is inside "/data". That is what a check such
     * as "is this inside the uploads directory?" needs, as reading or writing the path goes wherever
     * its symlinks lead. A path that is itself a symlink is judged by where it points, so to check
     * where a symlink itself is, check its dirname() instead. Neither path needs to exist.
     *
     * @param string $path - the path to check.
     *
     * @param string $directory - the directory.
     *
     * @param bool $resolveSymlinks - true (the default) to follow symlinks first. False to compare
     * the paths as they are written (after tidying them with normalisePath()), without checking the
     * filesystem, e.g. for paths that are already real, or the targets of symlinks themselves.
     *
     * @return bool - true if $path is $directory, or anywhere inside it.
     */
    public static function isWithinDirectory(string $path, string $directory, bool $resolveSymlinks = true): bool
    {
        $comparedPath = $resolveSymlinks ? self::resolvePath($path) : self::normalisePath($path);
        $comparedDirectory = $resolveSymlinks ? self::resolvePath($directory) : self::normalisePath($directory);

        # Compare with a trailing slash, so that e.g. /a/bc doesn't count as being inside /a/b.
        return (
               $comparedPath === $comparedDirectory
            || str_starts_with($comparedPath . "/", rtrim($comparedDirectory, "/") . "/")
        );
    }


    /**
     * Get the real absolute path of a path, following its symlinks, as far as it exists: the
     * longest part of it that exists is resolved with realpath(), and the rest (which doesn't exist
     * yet) is added on and tidied with normalisePath(). So unlike realpath(), this works for a path
     * that doesn't exist yet, e.g. "/srv/link/new/file.txt" with "/srv/link" pointing at "/data"
     * gives "/data/new/file.txt". A relative path is relative to the current working directory. A
     * broken symlink at the end can't be followed, so is left as the link's own path.
     *
     * @param string $path - the path to resolve.
     *
     * @return string - the absolute path, with the symlinks in its existing part followed.
     */
    public static function resolvePath(string $path): string
    {
        $absolutePath = self::isAbsolutePath($path) ? $path : getcwd() . "/" . $path;
        $existingPart = $absolutePath;
        $missingPart = "";

        # Go up until reaching a part that exists. The root always exists, so this always stops.
        while (realpath($existingPart) === false && dirname($existingPart) !== $existingPart)
        {
            $missingPart = "/" . basename($existingPart) . $missingPart;
            $existingPart = dirname($existingPart);
        }

        $realPart = realpath($existingPart);
        return self::normalisePath((($realPart === false) ? $existingPart : $realPart) . $missingPart);
    }


    /**
     * Check whether a path is absolute, rather than relative to some other directory: one starting
     * with "/". On Windows, this also accepts the absolute forms of a Windows path: one starting
     * with a drive letter (e.g. "C:\data" or "C:/data"), a UNC path (e.g. "\\server\share"), or
     * one starting with "\" (the root of the current drive). A drive letter without a slash
     * after it (e.g. "C:data") is relative to that drive's current directory, so isn't absolute.
     * Elsewhere, "C:\data" and "\data" are just unusual relative names, so they aren't absolute.
     *
     * @param string $path - the path to check.
     *
     * @return bool - true if it is absolute.
     */
    public static function isAbsolutePath(string $path): bool
    {
        $isWindowsAbsolute = PHP_OS_FAMILY === "Windows" && self::isWindowsAbsolutePath($path);
        return str_starts_with($path, "/") || $isWindowsAbsolute;
    }


    /**
     * Work out the absolute path a symlink's target points to, as the operating system would (e.g.
     * from readlink()), even if the link is broken. The
     * directory part is resolved with realpath() where it exists, as the system follows any
     * symlinks in it before applying "..". Where it doesn't exist (e.g. for a broken link), it is
     * worked out from the path alone.
     *
     * @param string $linkDirectory - the absolute path of the directory the symlink is in.
     *
     * @param string $linkTarget - the symlink's target, e.g. "../shared/data.txt". An absolute
     * target is resolved in the same way, ignoring $linkDirectory.
     *
     * @return string - the absolute path it points to, e.g. "/srv/shared/data.txt".
     */
    public static function resolveLinkTarget(string $linkDirectory, string $linkTarget): string
    {
        # Don't tidy the ".." parts out first: for "sub/../x.txt" where "sub" is itself a symlink, the
        # system goes up from wherever "sub" leads, which only realpath() on the path as written gets right.
        $joined = self::isAbsolutePath($linkTarget) ? $linkTarget : "{$linkDirectory}/{$linkTarget}";
        $realParent = realpath(dirname($joined));

        return ($realParent === false)
            ? self::normalisePath($joined)
            : self::normalisePath($realParent . "/" . basename($joined));
    }


    /**
     * Check whether a directory can be entered (to list it, or to reach or create what is in it),
     * which on Unix needs its execute permission. Windows has no execute permission for directories,
     * and is_executable() is always false for one there, so on Windows this is always true (whether
     * it can be read or written is checked separately).
     *
     * @param string $directory - the directory to check.
     *
     * @return bool - true if it can be entered.
     */
    public static function canEnterDirectory(string $directory): bool
    {
        return PHP_OS_FAMILY === "Windows" || is_executable($directory);
    }


    /**
     * Check whether new files can be created in a directory (and things in it renamed or deleted).
     * On Windows, is_writable() can be false for a directory that can be written to (e.g. one in
     * WSL, reached through \\wsl.localhost), so when it says no there, this tries creating (and
     * then deleting) a hidden file in it instead. Elsewhere, it is is_writable(). Either way, on
     * Unix, the directory must also be entered to use it (see canEnterDirectory()).
     *
     * @param string $directory - the directory to check.
     *
     * @return bool - true if it can be written to.
     */
    public static function canWriteToDirectory(string $directory): bool
    {
        $canWrite = is_writable($directory);

        if (!$canWrite && PHP_OS_FAMILY === "Windows" && is_dir($directory))
        {
            try
            {
                $probe = "{$directory}/.tmp-write-test-" . bin2hex(random_bytes(8));
            }
            catch (\Random\RandomException $e)
            {
                $probe = "";
            }

            # Suppress the warnings, as failing just means it can't be written to.
            $handle = ($probe === "") ? false : @fopen($probe, "x");
            $canWrite = ($handle !== false);

            if ($handle !== false)
            {
                fclose($handle);
                @unlink($probe);
            }
        }

        return $canWrite;
    }


    /**
     * Check whether a directory can be listed and entered, which is needed to find, delete or copy
     * what is in it. On Windows, is_readable() can be false for a directory that can be listed
     * (e.g. one in WSL, reached through \\wsl.localhost), so there, this tries opening it instead.
     *
     * @param string $directory - the directory to check.
     *
     * @return bool - true if it can be.
     */
    public static function canListDirectory(string $directory): bool
    {
        $canList = false;

        if (PHP_OS_FAMILY === "Windows")
        {
            # Suppress the warning, as failing just means it can't be listed.
            $handle = @opendir($directory);
            $canList = ($handle !== false);

            if ($handle !== false)
            {
                closedir($handle);
            }
        }
        else
        {
            $canList = is_readable($directory) && self::canEnterDirectory($directory);
        }

        return $canList;
    }


    /**
     * Check whether SELinux is enabled (enforcing or permissive), which labels every file, so a file
     * renamed in from another directory keeps that directory's label, and may then be refused
     * access where it ends up. On systems without SELinux (including macOS and Windows), this is
     * false.
     *
     * @return bool - true if it is enabled.
     */
    public static function isSelinuxEnabled(): bool
    {
        return file_exists("/sys/fs/selinux/enforce");
    }


    /**
     * Take a lock, for lockFile() and tryLockFile().
     *
     * @param string $filePath - the file to lock, which is created if it doesn't exist.
     *
     * @param FileLockTypeEnum $type - the kind of lock.
     *
     * @param bool $waitIfLocked - if something else already holds a lock that conflicts with it, whether to wait until
     * it's released (true), or give up straight away (false).
     *
     * @return bool - true if this got the lock (so it's now held here, until unlockFile()), or false if it didn't, as
     * something else held a conflicting lock and $waitIfLocked was false. Always true when waiting.
     *
     * @throws FilesystemException - if the file couldn't be opened, or locking it failed for a reason other than
     * something else holding a conflicting lock.
     */
    private static function takeLock(string $filePath, FileLockTypeEnum $type, bool $waitIfLocked): bool
    {
        # This creates the file if it doesn't exist. It MUST be a+ rather than w or w+, as w would empty the file.
        $openFile = function () use ($filePath) {
            return fopen($filePath, 'a+');
        };

        $fileHandle = Core::runCapturingWarning($openFile, $warning);

        if ($fileHandle === false)
        {
            throw new FilesystemException("Failed to open {$filePath} in order to lock it: {$warning}");
        }

        $operation = match ($type) {
            FileLockTypeEnum::EXCLUSIVE => LOCK_EX,
            FileLockTypeEnum::SHARED => LOCK_SH,
        };

        $operation = $waitIfLocked ? $operation : ($operation | LOCK_NB);
        $isLocked = flock($fileHandle, $operation, $wouldBlock);

        if ($isLocked)
        {
            self::$s_fileLocks[$filePath] = $fileHandle;
        }
        else
        {
            # Don't keep the handle open if we didn't get the lock, as unlockFile() would never be called for it.
            fclose($fileHandle);

            # $wouldBlock is only set when a non-blocking lock failed because something else holds the lock, which is
            # a normal result. Anything else is a genuine failure.
            if ($wouldBlock !== 1)
            {
                throw new FilesystemException("Failed to lock {$filePath}.");
            }
        }

        return $isLocked;
    }


    /**
     * Create a file with its contents, for replaceFileContents(), by writing them to a temporary file and renaming it
     * into place, so nothing ever sees the file half written.
     *
     * @param string $filepath - the file to create.
     *
     * @param string $contents - its contents.
     *
     * @param UseSystemTempDirEnum $useSystemTempDir - ALWAYS to use the system's temporary directory if it's on the
     * same filesystem (so the file can still be renamed into place). Anything else puts it next to the file.
     *
     * @return void
     *
     * @throws DirectoryDoesNotExistException - if the directory $filepath is in doesn't exist.
     * @throws FilesystemException - if it couldn't be written, or renamed into place.
     */
    private static function createFileAtomically(
        string $filepath,
        string $contents,
        UseSystemTempDirEnum $useSystemTempDir
    ): void
    {
        $tempLocation = ($useSystemTempDir === UseSystemTempDirEnum::ALWAYS)
            ? UseSystemTempDirEnum::WHEN_SAME_FS
            : UseSystemTempDirEnum::NEVER;

        $tmpFilepath = self::createReplacementFile($filepath, $tempLocation, PreserveOwnershipEnum::NO);
        $permissions = 0666 & ~umask();

        $isCreated = (
               @file_put_contents($tmpFilepath, $contents) === strlen($contents)
            && @chmod($tmpFilepath, $permissions)
            && @rename($tmpFilepath, $filepath)
        );

        if (!$isCreated)
        {
            @unlink($tmpFilepath);
            throw new FilesystemException("Failed to create {$filepath}.");
        }
    }


    /**
     * Add everything in a directory to a zip, for zipDir(), going into subdirectories. Symlinks are
     * added by addSymlinkToZip().
     *
     * @param ZipArchive $zip - the zip being written.
     *
     * @param string $directory - the real path of the directory whose contents to add.
     *
     * @param string $zipDirectory - the path in the zip to add them under, or "" for the top.
     *
     * @param array{source: string, zip: string, followSymlinks: bool, excluded: array<string, true>} $root - the
     * real path of the folder being zipped, its path in the zip ("" if its contents are at the top), whether to
     * follow symlinks pointing outside it, and the paths within it to leave out (see getRelativePathsWithin()).
     *
     * @param array<string> $ancestors - the real paths of the directories above this one that are
     * being zipped (including $directory), so following a symlink can't go round in circles.
     *
     * @param array<string> $brokenLinks - descriptions of the broken symlinks found, which aren't
     * added, and which this adds to.
     *
     * @return void
     *
     * @throws FilesystemException - if a directory or symlink couldn't be read, or following a
     * symlink would go round in circles.
     *
     * @throws BadArgumentException - only if the paths in the zip are a mix of absolute and
     * relative, which they never are.
     */
    private static function addDirectoryToZip(
        ZipArchive $zip,
        string $directory,
        string $zipDirectory,
        array $root,
        array $ancestors,
        array &$brokenLinks
    ): void
    {
        foreach (self::readDirectoryEntries($directory) as $entry)
        {
            $path = "{$directory}/{$entry}";

            # The top of the zip has no folder without $includeFolder, so nothing goes in front of those entries.
            $zipPath = ($zipDirectory === "") ? $entry : "{$zipDirectory}/{$entry}";

            # Its path within the folder being zipped, which is how the paths to leave out are kept. One that's left out
            # is skipped, along with everything in it.
            $pathInSource = ($root['zip'] === "") ? $zipPath : substr($zipPath, strlen($root['zip']) + 1);

            if (isset($root['excluded'][$pathInSource]))
            {
                continue;
            }

            if (is_link($path))
            {
                self::addSymlinkToZip($zip, $path, $zipPath, $root, $ancestors, $brokenLinks);
            }
            elseif (is_dir($path))
            {
                $zip->addEmptyDir($zipPath);
                self::addDirectoryToZip($zip, $path, $zipPath, $root, array_merge($ancestors, [$path]), $brokenLinks);
            }
            else
            {
                $zip->addFile($path, $zipPath);
            }
        }
    }


    /**
     * Add a symlink to a zip, for zipDir(). One pointing inside the folder being zipped is stored as
     * a symlink, relative to itself, so it still works wherever the zip is extracted. One pointing
     * outside it is stored as it is, or, when following symlinks, replaced by what it points to.
     *
     * @param ZipArchive $zip - the zip being written.
     *
     * @param string $linkPath - the path of the symlink.
     *
     * @param string $zipPath - the path in the zip to add it at.
     *
     * @param array{source: string, zip: string, followSymlinks: bool, excluded: array<string, true>} $root - see
     * addDirectoryToZip().
     *
     * @param array<string> $ancestors - see addDirectoryToZip().
     *
     * @param array<string> $brokenLinks - see addDirectoryToZip(). A broken symlink is added to this,
     * rather than to the zip.
     *
     * @return void
     *
     * @throws FilesystemException - if the symlink couldn't be read, or following it would go round
     * in circles.
     *
     * @throws BadArgumentException - only if the paths in the zip are a mix of absolute and
     * relative, which they never are.
     */
    private static function addSymlinkToZip(
        ZipArchive $zip,
        string $linkPath,
        string $zipPath,
        array $root,
        array $ancestors,
        array &$brokenLinks
    ): void
    {
        # Where it really leads, following any further links, which is false for a broken link. Its target as stored
        # is only read where it is needed, as on Windows that takes a call to PowerShell (see readLinkTarget()).
        $resolvedTarget = realpath($linkPath);

        # Tidied in the same way as the folder being zipped (see zipDir()), so the two can be compared.
        $realTarget = ($resolvedTarget === false) ? false : self::normalisePath($resolvedTarget);

        if ($realTarget === false)
        {
            $brokenLinks[] = "{$linkPath} (pointing at " . self::readLinkTarget($linkPath) . ")";
        }
        elseif (self::isWithinDirectory($realTarget, $root['source'], false))
        {
            # Without a folder at the top of the zip, its paths have nothing in front of them, not even a "/".
            $targetZipPath = ltrim($root['zip'] . substr($realTarget, strlen($root['source'])), "/");
            self::addZipSymlink($zip, $zipPath, self::relativePathBetween(dirname($zipPath), $targetZipPath));
        }
        elseif (!$root['followSymlinks'])
        {
            self::addZipSymlink($zip, $zipPath, self::readLinkTarget($linkPath));
        }
        elseif (is_dir($realTarget))
        {
            if (in_array($realTarget, $ancestors, true))
            {
                throw new FilesystemException(
                    "Can't follow the symlink {$linkPath}, as it points to {$realTarget}, which contains it, so " .
                    "following it would go round in circles."
                );
            }

            $zip->addEmptyDir($zipPath);
            $followedAncestors = array_merge($ancestors, [$realTarget]);
            self::addDirectoryToZip($zip, $realTarget, $zipPath, $root, $followedAncestors, $brokenLinks);
        }
        else
        {
            $zip->addFile($realTarget, $zipPath);
        }
    }


    /**
     * Add a symlink to a zip: an entry holding its target, marked as a symlink in the way unzip
     * tools (and unzip()) recognise.
     *
     * @param ZipArchive $zip - the zip being written.
     *
     * @param string $zipPath - the path in the zip to add it at.
     *
     * @param string $target - where the symlink points.
     *
     * @return void
     *
     * @throws FilesystemException - if it couldn't be added.
     */
    private static function addZipSymlink(ZipArchive $zip, string $zipPath, string $target): void
    {
        $added = (
               $zip->addFromString($zipPath, $target)
            && $zip->setExternalAttributesName($zipPath, ZipArchive::OPSYS_UNIX, self::SYMLINK_MODE << 16)
        );

        if (!$added)
        {
            throw new FilesystemException("Failed to add the symlink {$zipPath} to the zip: {$zip->getStatusString()}");
        }
    }


    /**
     * Find the entries in a zip that are symlinks.
     * @param ZipArchive $zip - the open zip.
     * @return array<string> - the names of the symlink entries.
     */
    private static function findZipSymlinkEntries(ZipArchive $zip): array
    {
        $entries = [];

        for ($index = 0; $index < $zip->numFiles; $index++)
        {
            $zip->getExternalAttributesIndex($index, $operatingSystem, $attributes);

            $isSymlink = (
                   ($operatingSystem === ZipArchive::OPSYS_UNIX)
                && ((($attributes >> 16) & 0170000) === (self::SYMLINK_MODE & 0170000))
            );

            if ($isSymlink)
            {
                $entries[] = $zip->getNameIndex($index);
            }
        }

        return $entries;
    }


    /**
     * Check the symlinks unzip() extracted, which ZipArchive::extractTo() writes as files holding
     * their targets: that each is a valid symlink, and (unless $trusted) points inside $destination.
     *
     * @param string $tmpDirectory - where the zip was extracted.
     *
     * @param string $destination - the real path of where it will be moved, which the symlinks'
     * targets are checked against.
     *
     * @param array<string> $entries - the names of the zip's symlink entries.
     *
     * @param bool $trusted - true to allow symlinks pointing outside $destination.
     *
     * @return array{problems: array<string>, targets: array<string, string>} - descriptions of the
     * problems found, and each valid symlink's entry name mapped to its target.
     */
    private static function checkExtractedSymlinks(
        string $tmpDirectory,
        string $destination,
        array $entries,
        bool $trusted
    ): array
    {
        $problems = [];
        $targets = [];

        foreach ($entries as $entry)
        {
            $finalPath = "{$destination}/{$entry}";
            $extractedPath = "{$tmpDirectory}/{$entry}";

            # A target can't be longer than this, so anything longer isn't a real symlink.
            $target = (is_file($extractedPath) && filesize($extractedPath) <= 4096)
                ? file_get_contents($extractedPath)
                : false;

            $isSafeName = !self::isAbsolutePath($entry) && !in_array("..", explode("/", $entry), true);
            $isValid = $target !== false && $target !== "" && $isSafeName;
            $resolvedTarget = $isValid ? self::resolveLinkTarget(dirname($finalPath), $target) : "";

            if (!$isValid)
            {
                $problems[] = "the zip has a symlink at {$finalPath}, which isn't a valid symlink.";
            }
            elseif (!$trusted && !self::isWithinDirectory($resolvedTarget, $destination))
            {
                $problems[] =
                    "the zip has a symlink at {$finalPath} pointing to {$target}, which is outside {$destination} " .
                    "(this is only allowed for a trusted zip).";
            }
            else
            {
                $targets[$entry] = $target;
            }
        }

        return ['problems' => $problems, 'targets' => $targets];
    }


    /**
     * Turn the checked symlinks unzip() extracted back into symlinks, where they are in the temporary
     * directory, on systems that can create any symlink (i.e. not Windows).
     *
     * @param string $tmpDirectory - where the zip was extracted.
     *
     * @param array<string, string> $targets - each symlink's entry name mapped to its target.
     *
     * @return array<string> - descriptions of the symlinks that couldn't be created.
     */
    private static function recreateExtractedSymlinks(string $tmpDirectory, array $targets): array
    {
        $problems = [];

        foreach ($targets as $entry => $target)
        {
            $extractedPath = "{$tmpDirectory}/{$entry}";
            $replaced = @unlink($extractedPath) && @symlink($target, $extractedPath);

            if (!$replaced)
            {
                $problems[] = "the symlink {$entry} couldn't be created.";
            }
        }

        return $problems;
    }


    /**
     * Plan the symlinks unzip() will create on Windows, where PHP can only create a symlink whose
     * target exists, and can't create a relative one. Each becomes an absolute symlink, made once
     * everything else is in place (or with $copy, a copy of what it points at, if that is inside the
     * zip). This checks first that each one's target will exist by then (following symlinks to
     * symlinks), that none would take the place of an existing directory, and (with $copy) that
     * none points at a folder above itself. Only if there are no problems are the files holding
     * their targets removed from the temporary directory, so they aren't moved into place.
     *
     * @param string $tmpDirectory - where the zip was extracted.
     *
     * @param string $destination - the real path of where it will be moved.
     *
     * @param array<string, string> $targets - each symlink's entry name mapped to its target.
     *
     * @param bool $copy - whether to copy what symlinks inside the zip point at, rather than link
     * to it.
     *
     * @return array{problems: array<string>, links: array<string, array{target: string, copy: bool}>}
     * - descriptions of the problems found, and each symlink's final path mapped to its absolute
     * target, and whether to copy it.
     */
    private static function planWindowsSymlinks(
        string $tmpDirectory,
        string $destination,
        array $targets,
        bool $copy
    ): array
    {
        $links = [];
        $normalisedDestination = self::normalisePath($destination);

        foreach ($targets as $entry => $target)
        {
            $finalPath = "{$normalisedDestination}/{$entry}";
            $absoluteTarget = self::resolveLinkTarget(dirname($finalPath), $target);
            $isInside = self::isWithinDirectory($absoluteTarget, $normalisedDestination, false);
            $links[$finalPath] = ['target' => $absoluteTarget, 'copy' => $copy && $isInside];
        }

        $problems = [];

        foreach ($links as $finalPath => $link)
        {
            $leadsTo = self::whereLinkWillLead($link['target'], $links, $tmpDirectory, $normalisedDestination);

            if ($leadsTo === "")
            {
                $problems[] = "the zip has a symlink at {$finalPath} pointing to {$link['target']}, which won't " .
                    "exist, and Windows can't create a symlink to something that doesn't exist.";
            }
            elseif (is_dir($finalPath) && !is_link($finalPath))
            {
                $problems[] = "the zip has a symlink at {$finalPath}, where there is already a directory.";
            }
            elseif ($link['copy'] && self::isWithinDirectory($finalPath, $link['target'], false))
            {
                $problems[] = "the zip has a symlink at {$finalPath} pointing to a folder above it, " .
                    "{$link['target']}, which can't be copied into itself.";
            }
        }

        if (count($problems) === 0)
        {
            foreach (array_keys($targets) as $entry)
            {
                @unlink("{$tmpDirectory}/{$entry}");
            }
        }

        return ['problems' => $problems, 'links' => $links];
    }


    /**
     * Work out where a path in the destination will lead once unzip() has put everything in place,
     * for planWindowsSymlinks(), following the planned symlinks it goes through.
     *
     * @param string $path - the absolute path to follow.
     *
     * @param array<string, array{target: string, copy: bool}> $links - the planned symlinks, by their
     * final paths (normalised).
     *
     * @param string $tmpDirectory - where the zip was extracted.
     *
     * @param string $destination - the destination's real path, normalised.
     *
     * @return string - the path it leads to, or "" if that won't exist (or the symlinks go round in
     * circles).
     */
    private static function whereLinkWillLead(
        string $path,
        array $links,
        string $tmpDirectory,
        string $destination
    ): string
    {
        $current = self::normalisePath($path);
        $hops = 0;
        $followedOne = true;

        # Swap the start of the path for a planned symlink's target wherever it goes through one, until it doesn't.
        while ($followedOne && $hops <= count($links))
        {
            $followedOne = false;

            foreach ($links as $linkPath => $link)
            {
                if (!$followedOne && self::isWithinDirectory($current, $linkPath, false))
                {
                    $current = self::normalisePath($link['target'] . substr($current, strlen($linkPath)));
                    $followedOne = true;
                    $hops++;
                }
            }
        }

        # Either it is in the zip (so in the temporary directory now), or it already exists.
        $inZip = (
               self::isWithinDirectory($current, $destination, false)
            && file_exists($tmpDirectory . substr($current, strlen($destination)))
        );

        $exists = !$followedOne && ($inZip || file_exists($current));
        return $exists ? $current : "";
    }


    /**
     * Create the symlinks unzip() planned on Windows (see planWindowsSymlinks()), now that everything
     * else is in place. One whose target is another symlink waits until that one exists. Anything
     * already at a symlink's path (a file, as directories were checked for) is replaced, as files
     * are by unzipping.
     *
     * @param array<string, array{target: string, copy: bool}> $links - each symlink's final path
     * mapped to its absolute target, and whether to copy it.
     *
     * @return void
     *
     * @throws FilesystemException - if a symlink couldn't be created, despite the checks. The rest of
     * the zip's contents are in place if this happens.
     */
    private static function createWindowsSymlinks(array $links): void
    {
        $toCreate = $links;
        $madeProgress = true;

        while (count($toCreate) > 0 && $madeProgress)
        {
            $madeProgress = false;

            foreach ($toCreate as $linkPath => $link)
            {
                # A folder being copied must not still be waiting for symlinks inside it.
                $isWaitingFor = function (string $otherPath) use ($link): bool {
                    return self::isWithinDirectory($otherPath, $link['target'], false);
                };

                $waiting = $link['copy'] && count(array_filter(array_keys($toCreate), $isWaitingFor)) > 0;

                if (file_exists($link['target']) && !$waiting)
                {
                    self::createWindowsSymlink($linkPath, $link['target'], $link['copy']);
                    unset($toCreate[$linkPath]);
                    $madeProgress = true;
                }
            }
        }

        if (count($toCreate) > 0)
        {
            throw new FilesystemException(
                "Unzipped everything apart from these symlinks, whose targets don't exist after all: " .
                implode(", ", array_keys($toCreate))
            );
        }
    }


    /**
     * Create one symlink (or copy) for createWindowsSymlinks(), replacing a file already there.
     * @param string $linkPath - where to create it.
     * @param string $target - the absolute path it points at, which exists.
     * @param bool $copy - true to copy what $target is, rather than link to it.
     * @return void
     * @throws FilesystemException - if it couldn't be created.
     */
    private static function createWindowsSymlink(string $linkPath, string $target, bool $copy): void
    {
        # Suppress the warnings, as we throw an exception instead. Windows wants "\\" in a symlink's target.
        $alreadyThere = file_exists($linkPath) || is_link($linkPath);
        $cleared = !$alreadyThere || self::unlinkFileOrSymlink($linkPath);

        $created = $copy
            ? $cleared && self::copyRecursively($target, $linkPath)
            : $cleared && @symlink(str_replace("/", DIRECTORY_SEPARATOR, $target), $linkPath);

        if (!$created)
        {
            throw new FilesystemException("Unzipped it, but failed to create the symlink {$linkPath} to {$target}.");
        }
    }


    /**
     * Read a symlink's target as it is stored, so that a relative one stays relative, even if the
     * link is broken. On Windows, PHP's readlink() gives the fully resolved absolute path instead
     * (and fails for a broken link), so this asks PowerShell there, which takes around half a
     * second, so only call it when the stored target is needed. It gives the target with "/" as
     * the separator there.
     *
     * @param string $linkPath - the symlink.
     *
     * @return string - its target, e.g. "../shared/data.txt".
     *
     * @throws FilesystemException - if it couldn't be read.
     */
    private static function readLinkTarget(string $linkPath): string
    {
        $target = "";

        if (PHP_OS_FAMILY === "Windows")
        {
            # -EncodedCommand wants base64 of UTF-16LE. The script is ASCII, so a 0 byte after each character does it.
            $encodedScript = base64_encode(preg_replace('/(.)/s', "\$1\0", self::WINDOWS_LINK_TARGET_SCRIPT));
            $command = "powershell -NoProfile -NonInteractive -EncodedCommand {$encodedScript}";

            try
            {
                $output = Core::runCommand($command, base64_encode($linkPath) . "\n");
            }
            catch (CommandFailedException $e)
            {
                throw new FilesystemException("Failed to read where the symlink {$linkPath} points.", 0, $e);
            }

            $decoded = base64_decode(trim($output), true);

            if ($decoded === false || $decoded === "")
            {
                throw new FilesystemException("Failed to read where the symlink {$linkPath} points.");
            }

            $target = self::tidyWindowsLinkTarget($decoded);
        }
        else
        {
            # Suppress the warning, as we throw an exception instead.
            $rawTarget = @readlink($linkPath);

            if ($rawTarget === false)
            {
                throw new FilesystemException("Failed to read where the symlink {$linkPath} points.");
            }

            $target = $rawTarget;
        }

        return $target;
    }


    /**
     * Tidy a symlink target that Windows stored, for readLinkTarget(): remove the "\\?\" that
     * marks a long path (e.g. "\\?\C:\data", or "\\?\UNC\server\share" for "\\server\share"), and
     * use "/" as the separator, which Windows accepts too, and other systems need.
     *
     * @param string $target - the target as Windows stored it.
     *
     * @return string - the tidied target.
     */
    private static function tidyWindowsLinkTarget(string $target): string
    {
        $withoutPrefix = match (true) {
            str_starts_with($target, "\\\\?\\UNC\\") => "\\\\" . substr($target, 8),
            str_starts_with($target, "\\\\?\\") => substr($target, 4),
            default => $target,
        };

        return str_replace("\\", "/", $withoutPrefix);
    }


    /**
     * Copy a file or a directory and everything in it, for createWindowsSymlink(). Symlinks inside
     * are copied as symlinks.
     *
     * @param string $source - the file or directory to copy.
     *
     * @param string $destination - where to copy it, where nothing is.
     *
     * @return bool - true if everything was copied.
     *
     * @throws FilesystemException - if a directory couldn't be read.
     */
    private static function copyRecursively(string $source, string $destination): bool
    {
        # Suppress the warnings, as the caller throws an exception instead.
        if (is_link($source))
        {
            $target = @readlink($source);
            $copied = ($target !== false) && @symlink($target, $destination);
        }
        elseif (is_dir($source))
        {
            $copied = @mkdir($destination);

            foreach ($copied ? self::readDirectoryEntries($source) : [] as $entry)
            {
                $copied = $copied && self::copyRecursively("{$source}/{$entry}", "{$destination}/{$entry}");
            }
        }
        else
        {
            $copied = @copy($source, $destination);
        }

        return $copied;
    }


    /**
     * Find anything that would stop mergeDirectoryInto() moving everything from $source into
     * $destination: a file where $destination has a directory, a directory where it has a file (or
     * a symlink), or an existing directory that can't be written to.
     *
     * @param string $source - the directory whose contents would be moved.
     *
     * @param string $destination - the directory they would be moved into.
     *
     * @return array<string> - descriptions of the problems found, which is empty if there are none.
     *
     * @throws FilesystemException - if one of the directories in $source can't be opened.
     */
    private static function findMergeProblems(string $source, string $destination): array
    {
        $problems = [];

        if (!self::canWriteToDirectory($destination) || !self::canEnterDirectory($destination))
        {
            $problems[] = "{$destination} can't be written to.";
        }

        foreach (self::readDirectoryEntries($source) as $entry)
        {
            $from = "{$source}/{$entry}";
            $to = "{$destination}/{$entry}";
            $fromIsDirectory = is_dir($from) && !is_link($from);
            $toExists = file_exists($to) || is_link($to);
            $toIsDirectory = is_dir($to) && !is_link($to);

            if ($toExists && $fromIsDirectory && $toIsDirectory)
            {
                $problems = array_merge($problems, self::findMergeProblems($from, $to));
            }
            elseif ($toExists && ($fromIsDirectory || $toIsDirectory))
            {
                $problems[] = $fromIsDirectory
                    ? "the zip has a directory at {$to}, where there is already a file."
                    : "the zip has a file at {$to}, where there is already a directory.";
            }
        }

        return $problems;
    }


    /**
     * Move everything in $source into $destination, merging directories that already exist there,
     * and replacing files that do (as ZipArchive::extractTo() would). Each emptied directory in
     * $source is removed as it goes. findMergeProblems() should have found no problems first.
     *
     * @param string $source - the directory to move everything out of.
     *
     * @param string $destination - the directory to move it into.
     *
     * @return void
     *
     * @throws FilesystemException - if something couldn't be moved. Anything already moved stays
     * moved, and the rest stays in $source.
     */
    private static function mergeDirectoryInto(string $source, string $destination): void
    {
        foreach (self::readDirectoryEntries($source) as $entry)
        {
            $from = "{$source}/{$entry}";
            $to = "{$destination}/{$entry}";

            if (is_dir($from) && !is_link($from) && is_dir($to) && !is_link($to))
            {
                self::mergeDirectoryInto($from, $to);

                # Suppress the warning: it is empty now, and is only the extraction's own temporary copy.
                @rmdir($from);
            }
            elseif (!@rename($from, $to))
            {
                # Suppress the warning, as we throw an exception instead.
                throw new FilesystemException(
                    "Failed to move {$from} to {$to}, despite checking it could be, so some of the unzipped " .
                    "contents are still in {$source}."
                );
            }
        }
    }


    /**
     * Get the device number of the filesystem a path is on, using the nearest directory above it that
     * exists if the path itself doesn't.
     *
     * @param string $path - an absolute path.
     *
     * @return int - the device number, which is the same for every path on the same filesystem.
     */
    private static function filesystemDeviceOf(string $path): int
    {
        $existingPath = $path;

        # "/" always exists, so this always stops.
        while (!file_exists($existingPath))
        {
            $existingPath = dirname($existingPath);
        }

        return stat($existingPath)['dev'];
    }


    /**
     * Choose where createReplacementFile() puts its file for UseSystemTempDirEnum::AUTO: first
     * whatever will work, then whatever is fastest, then the system's temporary directory:
     *  1. the system's temporary directory, if it is a tmpfs (held in memory) with room, and that
     *     much memory available. Writing there and copying back is about as fast as renaming, and
     *     keeps the original's ACLs and extended attributes.
     *  2. the system's temporary directory, if replaceWithFile() could rename a file from there over
     *     the original (it is on the same filesystem, and SELinux isn't enabled), and it has room.
     *  3. otherwise next to the original, if replaceWithFile() could then rename it over the
     *     original, which is the fastest way.
     *  4. otherwise the system's temporary directory, if it has room, as it would be copied back
     *     either way.
     *  5. otherwise next to the original, if that has room (and the system's temporary directory if
     *     neither does, which will then fail with the reason).
     *
     * @param string $filepath - the file it will replace (which needn't exist yet, but its directory
     * must).
     *
     * @param PreserveOwnershipEnum $preserveOwnership - what will be passed to replaceWithFile().
     *
     * @return bool - true to use the system's temporary directory, or false to put it next to the
     * original.
     *
     * @throws BadArgumentException - never in practice: only if the system's temporary directory
     * weren't an absolute path.
     */
    private static function shouldUseSystemTempDir(string $filepath, PreserveOwnershipEnum $preserveOwnership): bool
    {
        $directory = realpath(dirname($filepath));
        # The new contents aren't known yet, so judge the room needed by the original's size.
        $neededBytes = is_file($filepath) ? (int)filesize($filepath) : 0;
        $systemTmpDirectory = sys_get_temp_dir();
        $isWritable = self::canWriteToDirectory($directory) && self::canEnterDirectory($directory);
        $hasRoom = $isWritable && self::hasFreeSpace($directory, $neededBytes);
        $systemIsTmpfs = self::isTmpfsIfKnown($systemTmpDirectory);

        # A tmpfs (e.g. /tmp on Debian 13) can be allowed more space than there is free memory, so filling it could push
        # the system into swap. Only count it as having room if the memory is free too.
        $systemHasRoom = (
               self::canWriteToDirectory($systemTmpDirectory)
            && self::hasFreeSpace($systemTmpDirectory, $neededBytes)
            && (!$systemIsTmpfs || self::hasFreeMemory($neededBytes))
        );

        $fileCouldBeRenamed = self::couldRenameOver($filepath, $preserveOwnership);
        $couldRenameFromNextTo = $hasRoom && $fileCouldBeRenamed;

        $couldRenameFromSystem = (
               $systemHasRoom
            && $fileCouldBeRenamed
            && !self::isSelinuxEnabled()
            && self::isOnSameFilesystem($systemTmpDirectory, $directory)
        );

        return (
               ($systemIsTmpfs && $systemHasRoom)
            || $couldRenameFromSystem
            || (!$couldRenameFromNextTo && ($systemHasRoom || !$hasRoom))
        );
    }


    /**
     * Check whether replaceWithFile() could rename a file next to $filepath over it (see
     * canReplaceByRenaming()), including whether it could keep the owner and group, as far as can
     * be told before the file exists.
     *
     * @param string $filepath - the original file.
     *
     * @param PreserveOwnershipEnum $preserveOwnership - what will be passed to replaceWithFile().
     *
     * @return bool - true if it could.
     */
    private static function couldRenameOver(string $filepath, PreserveOwnershipEnum $preserveOwnership): bool
    {
        $details = (is_file($filepath) && !is_link($filepath)) ? @lstat($filepath) : false;
        $ownershipKeepable = $preserveOwnership === PreserveOwnershipEnum::NO;

        # A new file belongs to whoever makes it, and only root can give it to another user, or to a group they're
        # not in. Without the posix extension, this can't be checked, so assume it can't.
        if (!$ownershipKeepable && $details !== false && function_exists('posix_geteuid'))
        {
            $userId = posix_geteuid();
            $groupIds = array_merge([posix_getegid()], posix_getgroups());

            $ownershipKeepable = (
                   ($userId === 0)
                || ($details['uid'] === $userId && in_array($details['gid'], $groupIds, true))
            );
        }

        return $details !== false && $details['nlink'] === 1 && $ownershipKeepable;
    }


    /**
     * Read the mounted filesystems from /proc/mounts on Linux, for isTmpfs().
     *
     * @return array<array{0: string, 1: string}> - each mount's mount point and filesystem type, in
     * the order they were mounted.
     *
     * @throws UnsupportedPlatformException - if /proc/mounts can't be read.
     */
    private static function readLinuxMounts(): array
    {
        # Suppress the warning, as we throw an exception instead.
        $lines = @file("/proc/mounts", FILE_IGNORE_NEW_LINES);

        if ($lines === false)
        {
            throw new UnsupportedPlatformException("isTmpfs: /proc/mounts can't be read.");
        }

        $decodeOctalEscape = self::decodeOctalEscape(...);
        $mounts = [];

        foreach ($lines as $line)
        {
            # Each line is "device mount-point type options ...", with spaces etc. in paths written as octal (\040).
            $fields = explode(" ", $line);
            $mountPoint = preg_replace_callback('/\\\\([0-7]{3})/', $decodeOctalEscape, $fields[1] ?? "");
            $mounts[] = [$mountPoint, $fields[2] ?? ""];
        }

        return $mounts;
    }


    /**
     * Read the mounted filesystems from the output of the mount command on macOS and BSD, for
     * isTmpfs(). Each line looks like "/dev/disk3s1 on / (apfs, local, journaled)", or
     * "tmpfs on /tmp (tmpfs, local)", where the mount point can contain spaces.
     *
     * @param string $output - what the mount command printed.
     *
     * @return array<array{0: string, 1: string}> - each mount's mount point and filesystem type, in
     * the order they were listed.
     */
    private static function parseMountCommandOutput(string $output): array
    {
        $mounts = [];

        foreach (explode("\n", $output) as $line)
        {
            if (preg_match('/^.+? on (.+) \(([^,)]+)/', $line, $match) === 1)
            {
                $mounts[] = [$match[1], trim($match[2])];
            }
        }

        return $mounts;
    }


    /**
     * Find the type of the filesystem a path is on, for isTmpfs(): that of the mount with the
     * longest mount point that contains it. A later mount on the same mount point is mounted over
     * an earlier one, so wins.
     *
     * @param string $realPath - the real path to look up.
     *
     * @param array<array{0: string, 1: string}> $mounts - each mount's mount point and type.
     *
     * @return string - the filesystem type, or "" if no mount contains it.
     */
    private static function filesystemTypeAt(string $realPath, array $mounts): string
    {
        $longestMountPoint = "";
        $type = "";

        foreach ($mounts as [$mountPoint, $mountType])
        {
            # Don't follow symlinks in the mount points, which could set off automounts, or hang on a network mount.
            $contains = ($mountPoint !== "") && self::isWithinDirectory($realPath, $mountPoint, false);

            if ($contains && strlen($mountPoint) >= strlen($longestMountPoint))
            {
                $longestMountPoint = $mountPoint;
                $type = $mountType;
            }
        }

        return $type;
    }


    /**
     * Check whether a directory is on a tmpfs, for UseSystemTempDirEnum::AUTO, treating "can't tell"
     * as no (see isTmpfs()).
     *
     * @param string $directory - the directory.
     *
     * @return bool - true if it is known to be on a tmpfs.
     */
    private static function isTmpfsIfKnown(string $directory): bool
    {
        try
        {
            $isTmpfs = self::isTmpfs($directory);
        }
        catch (CoreLibsException $e)
        {
            $isTmpfs = false;
        }

        return $isTmpfs;
    }


    /**
     * Turn an octal escape from /proc/mounts (e.g. "\040" for a space) back into its character.
     * @param array<string> $match - the preg match, whose first group is the three octal digits.
     * @return string - the character.
     */
    private static function decodeOctalEscape(array $match): string
    {
        return chr(octdec($match[1]));
    }


    /**
     * Check whether there is at least a number of bytes of memory available, from /proc/meminfo.
     * @param int $bytes - how many bytes are needed.
     * @return bool - true if there is, or if it can't be told (so the choice isn't based on a guess).
     */
    private static function hasFreeMemory(int $bytes): bool
    {
        try
        {
            $hasFreeMemory = Core::getMemory(MemoryTypeEnum::AVAILABLE, DataSizeUnitEnum::BYTES) >= $bytes;
        }
        catch (CoreLibsException $e)
        {
            $hasFreeMemory = true;
        }

        return $hasFreeMemory;
    }


    /**
     * Check whether a directory's filesystem has at least a number of bytes free.
     *
     * @param string $directory - the directory.
     *
     * @param int $bytes - how many bytes are needed.
     *
     * @return bool - true if there is room, or if it can't be told (so the choice isn't based on a
     * guess).
     */
    private static function hasFreeSpace(string $directory, int $bytes): bool
    {
        # Suppress the warning: if it can't be told, assume there is room.
        $freeBytes = @disk_free_space($directory);
        return ($freeBytes === false) || ($freeBytes >= $bytes);
    }


    /**
     * Check whether replaceWithFile() could rename a temporary file over the original, rather than
     * copying it back: the temporary file must be on the same filesystem, and in the same directory
     * if SELinux is enabled (so it has the same SELinux label as a new file there would get), the
     * original must be a regular file, not a symlink, with no other hard links (which would keep
     * the old contents), and the directory must be writable.
     *
     * @param string $filepath - the original file.
     *
     * @param string $tmpFilepath - the temporary file with the new contents.
     *
     * @return bool - true if it could be renamed, as far as can be told before trying.
     *
     * @throws BadArgumentException - only if given relative paths, which the callers never do.
     */
    private static function canReplaceByRenaming(string $filepath, string $tmpFilepath): bool
    {
        $directory = realpath(dirname($filepath));
        $details = is_file($filepath) && !is_link($filepath) ? @lstat($filepath) : false;

        $tmpDirectory = realpath(dirname($tmpFilepath));

        $isRenamableFromElsewhere = (
               ($tmpDirectory !== false)
            && !self::isSelinuxEnabled()
            && self::isOnSameFilesystem($tmpDirectory, $directory)
        );

        $isRenamableFromThere = ($tmpDirectory === $directory) || $isRenamableFromElsewhere;

        return (
               $directory !== false
            && $details !== false
            && $details['nlink'] === 1
            && $isRenamableFromThere
            && self::canWriteToDirectory($directory)
            && self::canEnterDirectory($directory)
        );
    }


    /**
     * Rename a temporary file over the original for replaceWithFile(), after giving it the
     * original's owner, group and permissions.
     *
     * @param string $filepath - the original file.
     *
     * @param string $tmpFilepath - the temporary file with the new contents.
     *
     * @param PreserveOwnershipEnum $preserveOwnership - anything other than NO only renames it if
     * the owner and group could be kept.
     *
     * @return bool - true if it was renamed, or false if it wasn't, in which case both files are
     * left in place, so the contents can be copied back instead.
     */
    private static function replaceByRenaming(
        string $filepath,
        string $tmpFilepath,
        PreserveOwnershipEnum $preserveOwnership
    ): bool
    {
        $original = stat($filepath);
        $tmp = stat($tmpFilepath);

        # Set the owner and group before the permissions, as changing the owner can clear the setuid and setgid bits.
        # Only root can change the owner, and only to a group it is in for anyone else, so just try, then check.
        # Suppress the warnings, as whether it worked is checked below.
        if ($tmp['uid'] !== $original['uid'])
        {
            @chown($tmpFilepath, $original['uid']);
        }

        if ($tmp['gid'] !== $original['gid'])
        {
            @chgrp($tmpFilepath, $original['gid']);
        }

        clearstatcache(true, $tmpFilepath);
        $tmp = stat($tmpFilepath);
        $ownershipKept = ($tmp['uid'] === $original['uid']) && ($tmp['gid'] === $original['gid']);

        return (
               ($ownershipKept || $preserveOwnership === PreserveOwnershipEnum::NO)
            && @chmod($tmpFilepath, $original['mode'] & 07777)
            && @rename($tmpFilepath, $filepath)
        );
    }


    /**
     * Copy the contents of a temporary file into the original in place for replaceWithFile(), then
     * delete it (see replaceWithFile()).
     *
     * @param string $filepath - the original file.
     *
     * @param string $tmpFilepath - the temporary file with the new contents.
     *
     * @return void
     *
     * @throws FilesystemException - if the contents could not be copied across.
     */
    private static function replaceByCopying(string $filepath, string $tmpFilepath): void
    {
        # Suppress the warnings, as we throw an exception instead.
        $source = @fopen($tmpFilepath, "r");
        $target = @fopen($filepath, "r+");

        if ($source === false || $target === false)
        {
            # Nothing has been written yet, so the original is untouched, and the temporary file isn't needed.
            if ($source !== false)
            {
                fclose($source);
            }

            @unlink($tmpFilepath);
            throw new FilesystemException("Failed to open {$filepath} to write its new contents to.");
        }

        $newSize = fstat($source)['size'];

        # Write over the old contents first, then cut off whatever is left of them, so the file is only ever
        # shortened once the new contents are all in place.
        # stream_copy_to_stream() returns false for nothing to copy on Windows, so an empty file needs no copying.
        $succeeded = (
               ($newSize === 0 || stream_copy_to_stream($source, $target) === $newSize)
            && ftruncate($target, $newSize)
            && fflush($target)
        );

        fclose($source);
        fclose($target);

        if (!$succeeded)
        {
            throw new FilesystemException(
                "Failed to write the new contents of {$filepath}, so it may be incomplete. The complete new contents " .
                "are in {$tmpFilepath}."
            );
        }

        @unlink($tmpFilepath);
    }


    /**
     * Check the prefix given for a temporary file or directory's name, for tmpFile() and tmpDir(), so it can't put
     * it anywhere else (e.g. "../").
     *
     * @throws BadArgumentException - if it has anything but letters, digits, dots, dashes and underscores, or is over
     * 64 characters.
     */
    private static function checkTmpPrefix(string $methodName, string $prefix): void
    {
        if (preg_match('/^[A-Za-z0-9._-]{0,64}$/', $prefix) !== 1)
        {
            throw new BadArgumentException(
                "{$methodName}: \$prefix can only have letters, digits, dots, dashes and underscores, and be up to " .
                "64 characters, but is \"{$prefix}\"."
            );
        }
    }


    /**
     * Make a random name for a temporary file or directory, e.g. "tmp-1a2b3c4d5e6f7a8b".
     *
     * @param string $prefix - what the name starts with.
     *
     * @return string - the prefix, followed by 16 random hex characters.
     *
     * @throws FilesystemException - if no random bytes could be got (which only happens if the system
     * has no source of randomness).
     */
    private static function randomName(string $prefix): string
    {
        try
        {
            $randomPart = bin2hex(random_bytes(8));
        }
        catch (\Random\RandomException $e)
        {
            throw new FilesystemException("Failed to make a random name for a temporary file or directory.", 0, $e);
        }

        return $prefix . $randomPart;
    }


    /**
     * Get the directory to make temporary things in, for updateSymlink() (and similar), so they can then be renamed
     * into $sameFilesystemAs. A rename can't move anything to another filesystem, so it must be on the same one.
     *
     * @param string $methodName - the method it's for, for the messages.
     *
     * @param string|null $workDirectory - the directory the caller asked for, or null for the system's temporary
     * directory if it is on the same filesystem as $sameFilesystemAs, and otherwise $sameFilesystemAs itself.
     *
     * @param string $sameFilesystemAs - the directory they'll be renamed into, which must exist.
     *
     * @return string - the directory to use.
     *
     * @throws BadArgumentException - if $workDirectory isn't a directory that can be written to, on the same
     * filesystem as $sameFilesystemAs.
     */
    private static function getWorkDirectory(
        string $methodName,
        ?string $workDirectory,
        string $sameFilesystemAs
    ): string
    {
        $realSameFilesystemAs = realpath($sameFilesystemAs);

        if ($workDirectory === null)
        {
            $systemTmpDirectory = sys_get_temp_dir();

            $useSystemTmp = (
                   self::canWriteToDirectory($systemTmpDirectory)
                && self::isOnSameFilesystem($systemTmpDirectory, $realSameFilesystemAs)
            );

            $chosen = $useSystemTmp ? $systemTmpDirectory : $sameFilesystemAs;
        }
        elseif (!is_dir($workDirectory) || !self::canWriteToDirectory($workDirectory))
        {
            throw new BadArgumentException(
                "{$methodName}: \$workDirectory ({$workDirectory}) must be a directory that can be written to."
            );
        }
        elseif (!self::isOnSameFilesystem(self::normalisePath(realpath($workDirectory)), $realSameFilesystemAs))
        {
            throw new BadArgumentException(
                "{$methodName}: \$workDirectory ({$workDirectory}) must be on the same filesystem as " .
                "{$sameFilesystemAs}, as a rename can't move anything between filesystems. Leave it out to have one " .
                "chosen for you."
            );
        }
        else
        {
            $chosen = $workDirectory;
        }

        return $chosen;
    }


    /**
     * Check the directory that replaceDir() or replaceSymlink() is to put in place, and get its real path.
     *
     * @param string $methodName - the method it's for, for the messages.
     *
     * @param string $newDirectory - the directory to put in place, as it was given.
     *
     * @param string|null $realOldDirectory - the real path of the directory it replaces, or null if there isn't one
     * (a broken symlink).
     *
     * @return string - the real path of $newDirectory.
     *
     * @throws DirectoryDoesNotExistException - if there's no directory at $newDirectory.
     *
     * @throws BadArgumentException - if it is a symlink (which would be moved, rather than what it points to), or it
     * and the old directory are the same, or one is inside the other.
     */
    private static function checkNewDirectory(
        string $methodName,
        string $newDirectory,
        ?string $realOldDirectory
    ): string
    {
        $newDirectory = rtrim($newDirectory, "/");

        if (is_link($newDirectory))
        {
            throw new BadArgumentException(
                "{$methodName}: \$newDirectory ({$newDirectory}) is a symlink, which would be moved rather than what " .
                "it points to. Pass the directory itself."
            );
        }

        if (!is_dir($newDirectory))
        {
            throw new DirectoryDoesNotExistException("{$methodName}: there is no directory at {$newDirectory}.");
        }

        $realNewDirectory = self::normalisePath(realpath($newDirectory));

        $overlaps = (
               $realOldDirectory !== null
            && (
                   self::isWithinDirectory($realNewDirectory, $realOldDirectory, false)
                || self::isWithinDirectory($realOldDirectory, $realNewDirectory, false)
            )
        );

        if ($overlaps)
        {
            throw new BadArgumentException(
                "{$methodName}: {$newDirectory} and {$realOldDirectory} are the same, or one is inside the other."
            );
        }

        return $realNewDirectory;
    }


    /**
     * Check the work directory isn't inside either of the directories being swapped, as it would then be moved along
     * with them, for replaceDir() and replaceSymlink().
     *
     * @throws BadArgumentException
     */
    private static function checkWorkDirectoryIsOutside(
        string $methodName,
        string $workDirectory,
        ?string $realOldDirectory,
        string $realNewDirectory
    ): void
    {
        $realWorkDirectory = self::normalisePath(realpath($workDirectory));

        foreach ([$realOldDirectory, $realNewDirectory] as $directory)
        {
            if ($directory !== null && self::isWithinDirectory($realWorkDirectory, $directory, false))
            {
                throw new BadArgumentException(
                    "{$methodName}: \$workDirectory ({$workDirectory}) is inside {$directory}, so would be moved " .
                    "along with it."
                );
            }
        }
    }


    /**
     * Check that nothing is already in the new directory where the kept paths would be copied, as one of the two
     * would be lost, for replaceDir() and replaceSymlink().
     *
     * @param string[] $keptPaths - the paths to keep, relative to the directories.
     *
     * @throws BadArgumentException
     */
    private static function checkKeptPathsAreFree(string $methodName, array $keptPaths, string $realNewDirectory): void
    {
        foreach ($keptPaths as $keptPath)
        {
            $destination = "{$realNewDirectory}/{$keptPath}";

            if (file_exists($destination) || is_link($destination))
            {
                throw new BadArgumentException(
                    "{$methodName}: {$keptPath} is in \$keepPaths, but there's already something at {$destination}, " .
                    "which one of the two would replace."
                );
            }
        }
    }


    /**
     * Put a new directory in place of an old one (or a symlink), for replaceDir() and replaceSymlink(), once their
     * arguments have been checked: move the new directory onto the same filesystem if it isn't, give it the old
     * one's permissions (and owner and group), copy the kept paths into it, swap the two, and delete the old one. If
     * anything fails before the swap is done, everything this did is undone, as far as it can be.
     *
     * @param string $methodName - the method it's for, for the messages.
     *
     * @param string $realPath - the real path of what is replaced: the old directory, or the symlink.
     *
     * @param string $realNewDirectory - the real path of the directory to put in its place.
     *
     * @param string|null $realContentsDirectory - the real path of the directory to take the permissions, owner,
     * group and kept paths from: the old directory, or what the symlink points to, or null for a broken symlink.
     *
     * @param string[] $keptPaths - the paths to keep, relative to the directories.
     *
     * @param string $workDirectory - where to move things to, on the same filesystem as $realPath.
     *
     * @param PreserveOwnershipEnum $preserveOwnership - whether to keep the owner and group.
     *
     * @param string|null $oldLinkTarget - the symlink's target, when replacing a symlink, or null for a directory.
     *
     * @return void
     *
     * @throws FilesystemException
     */
    private static function swapInNewDirectory(
        string $methodName,
        string $realPath,
        string $realNewDirectory,
        ?string $realContentsDirectory,
        array $keptPaths,
        string $workDirectory,
        PreserveOwnershipEnum $preserveOwnership,
        ?string $oldLinkTarget
    ): void
    {
        $isSymlink = ($oldLinkTarget !== null);

        # A rename can't move anything between filesystems, so a new directory on another one is moved (copied) into
        # the work directory first. This is the slow part, and nothing that is in use has changed yet.
        $isNewOnSameFilesystem = self::isOnSameFilesystem($realNewDirectory, dirname($realPath));
        $stagedDirectory = $realNewDirectory;

        if (!$isNewOnSameFilesystem)
        {
            $stagedDirectory = "{$workDirectory}/" . self::randomName(".tmp-new-");
            self::moveDir($realNewDirectory, $stagedDirectory, preserveOwnership: $preserveOwnership);
        }

        $copiedPaths = [];

        try
        {
            if ($realContentsDirectory !== null)
            {
                self::copyPermissionsAndOwnership($realContentsDirectory, $stagedDirectory, $preserveOwnership);

                foreach ($keptPaths as $keptPath)
                {
                    $copiedPaths[] = self::copyKeptPath(
                        "{$realContentsDirectory}/{$keptPath}",
                        $stagedDirectory,
                        $keptPath,
                        $preserveOwnership
                    );
                }
            }

            $oldAside = self::swapPaths($methodName, $realPath, $stagedDirectory, $workDirectory, $oldLinkTarget);
        }
        catch (\Throwable $e)
        {
            # Nothing in use has changed, so undo what was done to the new directory, as far as it can be.
            foreach (array_reverse($copiedPaths) as $copiedPath)
            {
                self::removeQuietly($copiedPath);
            }

            if (!$isNewOnSameFilesystem && is_dir($stagedDirectory))
            {
                try
                {
                    self::moveDir($stagedDirectory, $realNewDirectory, preserveOwnership: $preserveOwnership);
                }
                catch (\Throwable $moveBackError)
                {
                    throw new FilesystemException(
                        "{$methodName}: {$e->getMessage()} Nothing in use was changed, but the new directory " .
                        "couldn't be moved back from {$stagedDirectory} ({$moveBackError->getMessage()}).",
                        0,
                        $e
                    );
                }
            }

            throw $e;
        }

        # The swap is done. What's left of the old one is deleted: the old directory, or (after swapping a symlink and a
        # directory in one step) the symlink, now where the new directory was.
        if ($oldAside !== null && $isSymlink)
        {
            self::removeSymlink($oldAside);
        }
        elseif ($oldAside !== null)
        {
            try
            {
                self::deleteDir($oldAside);
            }
            catch (\Throwable $e)
            {
                throw new FilesystemException(
                    "{$methodName}: {$realPath} was replaced, but its old contents couldn't be deleted, so are still " .
                    "in {$oldAside}: {$e->getMessage()}",
                    0,
                    $e
                );
            }
        }
    }


    /**
     * Swap the new directory into place, for swapInNewDirectory(): in one atomic step with "mv --exchange" where that
     * is available (Linux, with coreutils 9.5 or later), and otherwise by moving the old one aside (or removing the
     * symlink) and moving the new one into its place, putting the old one back if that fails.
     *
     * @param string $methodName - the method it's for, for the messages.
     *
     * @param string $realPath - what is replaced: the old directory, or the symlink.
     *
     * @param string $stagedDirectory - the new directory, on the same filesystem.
     *
     * @param string $workDirectory - where to move the old directory aside to.
     *
     * @param string|null $oldLinkTarget - the symlink's target, when replacing a symlink, or null for a directory.
     *
     * @return string|null - where what was replaced now is, for it to be deleted, or null if it's already gone (a
     * symlink that was removed).
     *
     * @throws FilesystemException - if it couldn't be swapped, in which case $realPath is as it was.
     */
    private static function swapPaths(
        string $methodName,
        string $realPath,
        string $stagedDirectory,
        string $workDirectory,
        ?string $oldLinkTarget
    ): ?string
    {
        $isSymlink = ($oldLinkTarget !== null);

        if (self::tryToExchangePaths($stagedDirectory, $realPath, $isSymlink))
        {
            # The old one is now where the new one was.
            $oldAside = $stagedDirectory;
        }
        elseif ($isSymlink)
        {
            if (!self::unlinkFileOrSymlink($realPath))
            {
                throw new FilesystemException("{$methodName}: failed to remove the symlink {$realPath}, to replace it");
            }

            if (!self::renameRetryingOnWindows($stagedDirectory, $realPath, $warning))
            {
                $putBack = @symlink(self::getCreatableLinkTarget(dirname($realPath), $oldLinkTarget), $realPath);
                $reason = $warning ?? "unknown error";
                $outcome = $putBack ? "so the symlink was put back" : "and the symlink couldn't be put back";

                throw new FilesystemException(
                    "{$methodName}: failed to move the new directory into place ({$reason}), {$outcome}."
                );
            }

            $oldAside = null;
        }
        else
        {
            $oldAside = "{$workDirectory}/" . self::randomName(".tmp-old-");

            if (!self::renameRetryingOnWindows($realPath, $oldAside, $warning))
            {
                $reason = $warning ?? "unknown error";
                throw new FilesystemException("{$methodName}: failed to move {$realPath} aside: {$reason}");
            }

            if (!self::renameRetryingOnWindows($stagedDirectory, $realPath, $warning))
            {
                $putBack = self::renameRetryingOnWindows($oldAside, $realPath, $putBackWarning);
                $reason = $warning ?? "unknown error";
                $failedOutcome = "and the old one couldn't be put back, from {$oldAside}";
                $outcome = $putBack ? "so the old one was put back" : $failedOutcome;

                throw new FilesystemException(
                    "{$methodName}: failed to move the new directory into place ({$reason}), {$outcome}."
                );
            }
        }

        return $oldAside;
    }


    /**
     * Swap two paths in one atomic step, with Linux's "mv --exchange" (coreutils 9.5 or later), where it is available.
     * Anything that stops it (an older mv that doesn't know the option, another system's mv, or a filesystem that
     * can't do it) changes nothing, so the caller can fall back to another way. It's run by name, through the PATH.
     *
     * @param string $path1 - one path.
     *
     * @param string $path2 - the other.
     *
     * @param bool $path2IsSymlink - whether $path2 is a symlink (and $path1 a directory), to check nothing changed if
     * it fails.
     *
     * @return bool - true if they were swapped.
     *
     * @throws FilesystemException - if the exchange failed, but the paths aren't as they were, so it's unsafe to carry
     * on.
     */
    private static function tryToExchangePaths(string $path1, string $path2, bool $path2IsSymlink): bool
    {
        $exchanged = false;

        if (PHP_OS_FAMILY === "Linux")
        {
            $escapedPaths = escapeshellarg($path1) . " " . escapeshellarg($path2);
            $command = "mv --exchange --no-target-directory -- {$escapedPaths}";

            try
            {
                Core::runCommand($command);
                $exchanged = true;
            }
            catch (CommandFailedException $e)
            {
                clearstatcache();
                $isPath2Unchanged = $path2IsSymlink ? is_link($path2) : is_dir($path2);
                $unchanged = (is_dir($path1) && !is_link($path1) && $isPath2Unchanged);

                if (!$unchanged)
                {
                    throw new FilesystemException(
                        "Failed to swap {$path1} and {$path2}, and they aren't as they were, so nothing more was " .
                        "done: {$e->getMessage()}",
                        0,
                        $e
                    );
                }
            }
        }

        return $exchanged;
    }


    /**
     * Give a copy the permissions of what it was copied from, and its owner and group as $preserveOwnership says. This
     * does nothing on Windows, which has no Unix permissions or owners.
     *
     * @throws FilesystemException - if the permissions couldn't be set, or with YES, the owner or group couldn't be.
     */
    private static function copyPermissionsAndOwnership(
        string $from,
        string $to,
        PreserveOwnershipEnum $preserveOwnership
    ): void
    {
        if (PHP_OS_FAMILY !== "Windows")
        {
            self::copyUnixPermissionsAndOwnership($from, $to, $preserveOwnership);
        }
    }


    /**
     * Do copyPermissionsAndOwnership()'s work, on a system with Unix permissions and owners.
     * @throws FilesystemException
     */
    private static function copyUnixPermissionsAndOwnership(
        string $from,
        string $to,
        PreserveOwnershipEnum $preserveOwnership
    ): void
    {
        clearstatcache(true, $from);
        $original = lstat($from);

        if ($original === false)
        {
            throw new FilesystemException("Failed to read the permissions of {$from}.");
        }

        if (!is_link($to) && !@chmod($to, $original['mode'] & 07777))
        {
            throw new FilesystemException("Failed to give {$to} the permissions of {$from}.");
        }

        clearstatcache(true, $to);
        $copy = lstat($to);
        $needsOwner = ($copy === false || $copy['uid'] !== $original['uid']);
        $needsGroup = ($copy === false || $copy['gid'] !== $original['gid']);

        if ($preserveOwnership !== PreserveOwnershipEnum::NO && ($needsOwner || $needsGroup))
        {
            try
            {
                if ($needsOwner)
                {
                    self::chown($to, $original['uid']);
                }

                if ($needsGroup)
                {
                    self::chgrp($to, $original['gid']);
                }
            }
            catch (FilesystemException $e)
            {
                if ($preserveOwnership === PreserveOwnershipEnum::YES)
                {
                    throw new FilesystemException(
                        "Couldn't give {$to} the owner and group of {$from} (only root can give something to another " .
                        "user), so nothing was changed: {$e->getMessage()}",
                        0,
                        $e
                    );
                }
            }
        }
    }


    /**
     * Copy a kept file, folder or symlink into the new directory, at the same place, creating any directories above
     * it there, with the original's permissions, and owner and group as $preserveOwnership says.
     *
     * @param string $from - the path to copy.
     *
     * @param string $newDirectory - the new directory to copy it into.
     *
     * @param string $relativePath - its path within the directories.
     *
     * @param PreserveOwnershipEnum $preserveOwnership - whether to keep the owner and group.
     *
     * @return string - the highest path this created in $newDirectory, to remove if it has to be undone.
     *
     * @throws FilesystemException
     */
    private static function copyKeptPath(
        string $from,
        string $newDirectory,
        string $relativePath,
        PreserveOwnershipEnum $preserveOwnership
    ): string
    {
        $to = "{$newDirectory}/{$relativePath}";
        $highestCreated = $to;

        while (!is_dir(dirname($highestCreated)))
        {
            $highestCreated = dirname($highestCreated);
        }

        if (!is_dir(dirname($to)))
        {
            self::mkdir(dirname($to), recursive: true);
        }

        self::copyEntry($from, $to, $preserveOwnership);
        return $highestCreated;
    }


    /**
     * Copy a file, a symlink (as a symlink), or a directory and everything in it, for copyKeptPath().
     * @throws FilesystemException
     */
    private static function copyEntry(string $from, string $to, PreserveOwnershipEnum $preserveOwnership): void
    {
        if (is_link($from))
        {
            $target = self::getCreatableLinkTarget(dirname($from), self::readLinkTarget($from));

            if (!@symlink($target, $to))
            {
                throw new FilesystemException("Failed to copy the symlink {$from} to {$to}.");
            }
        }
        elseif (is_dir($from))
        {
            self::mkdir($to);

            foreach (self::readDirectoryEntries($from) as $entry)
            {
                self::copyEntry("{$from}/{$entry}", "{$to}/{$entry}", $preserveOwnership);
            }
        }
        elseif (!is_file($from))
        {
            # E.g. a named pipe, which copy() would wait on forever, or a socket or device.
            throw new FilesystemException("Can't copy {$from}, as it isn't a file, directory or symlink.");
        }
        else
        {
            $copyFile = function () use ($from, $to): bool {
                return copy($from, $to);
            };

            if (Core::runCapturingWarning($copyFile, $warning) !== true)
            {
                $reason = $warning ?? "unknown error";
                throw new FilesystemException("Failed to copy {$from} to {$to}: {$reason}");
            }
        }

        self::copyPermissionsAndOwnership($from, $to, $preserveOwnership);
    }


    /**
     * Remove a file, symlink or directory (and everything in it) that this made, ignoring any failure, while undoing
     * something that already failed, so that the original failure is what gets reported.
     */
    private static function removeQuietly(string $path): void
    {
        try
        {
            if (is_dir($path) && !is_link($path))
            {
                self::deleteDir($path);
            }
            elseif (file_exists($path) || is_link($path))
            {
                self::unlinkFileOrSymlink($path);
            }
        }
        catch (\Throwable $e)
        {
            # Ignored, as this is only a best effort.
        }
    }


    /**
     * Get the target to create a symlink with. That's the target as given, apart from on Windows, where PHP can't
     * create a relative symlink, so it is made absolute, from the directory the link is in.
     *
     * @param string $linkDirectory - the directory the symlink is (or will be) in, which must exist.
     *
     * @param string $target - the target, relative to $linkDirectory, or absolute.
     *
     * @return string - the target to give symlink().
     */
    private static function getCreatableLinkTarget(string $linkDirectory, string $target): string
    {
        $isRelativeOnWindows = (PHP_OS_FAMILY === "Windows" && !self::isAbsolutePath($target));

        return $isRelativeOnWindows
            ? self::resolveLinkTarget(self::absolutePathKeepingSymlinks($linkDirectory), $target)
            : $target;
    }


    /**
     * Rename something, capturing the reason if it fails. On Windows, something that has a file open (often antivirus
     * or the search indexer, briefly) stops a rename, so there it is tried a few times, a tenth of a second apart,
     * before giving up.
     *
     * @param string $from - what to rename.
     *
     * @param string $to - its new path.
     *
     * @param string|null $warning - set to why the last attempt failed, or null.
     *
     * @return bool - true if it was renamed.
     */
    private static function renameRetryingOnWindows(string $from, string $to, ?string &$warning = null): bool
    {
        $maxAttempts = (PHP_OS_FAMILY === "Windows") ? 10 : 1;
        $renamed = false;

        $rename = function () use ($from, $to): bool {
            return rename($from, $to);
        };

        for ($attempt = 1; $attempt <= $maxAttempts && !$renamed; $attempt++)
        {
            if ($attempt > 1)
            {
                usleep(100000);
            }

            $renamed = (Core::runCapturingWarning($rename, $warning) === true);
        }

        return $renamed;
    }


    /**
     * Get how big a zip's contents will be once extracted, from the sizes it gives for each of its entries.
     * @return int - the total, in bytes.
     */
    private static function getZipExtractedSize(ZipArchive $zip): int
    {
        $totalBytes = 0;

        for ($index = 0; $index < $zip->numFiles; $index++)
        {
            $entry = $zip->statIndex($index);
            $totalBytes += ($entry === false) ? 0 : (int)$entry['size'];
        }

        return $totalBytes;
    }


    /**
     * Check a list of paths that a method was given within a directory (e.g. zipDir()'s $excludePaths), and give each
     * one's path within the directory, e.g. "a/.cache", whether the directory (or the path) was given through a symlink
     * or not. A path that can't be used would have no effect, so each must be a string, exist, and be inside the
     * directory, but not the directory itself.
     *
     * @param string $methodName - the method they're for, for the messages.
     *
     * @param string $parameterName - the parameter they were given as, for the messages.
     *
     * @param string $directory - the directory, as it was given. It can be a symlink to one.
     *
     * @param array<mixed> $paths - the paths, absolute or relative to $directory.
     *
     * @return string[] - their paths within $directory, without duplicates.
     *
     * @throws BadArgumentException - if one isn't a string, doesn't exist, isn't inside $directory, or is $directory
     * itself.
     */
    private static function getRelativePathsWithin(
        string $methodName,
        string $parameterName,
        string $directory,
        array $paths
    ): array
    {
        $directoryAsGiven = self::absolutePathKeepingSymlinks($directory);
        $directoryResolved = self::normalisePath(realpath($directory));
        $relativePaths = [];

        foreach ($paths as $path)
        {
            if (!is_string($path))
            {
                $type = get_debug_type($path);
                $message = "{$methodName}: each of \${$parameterName} must be a string, but one is {$type}.";
                throw new BadArgumentException($message);
            }

            $fullPath = self::isAbsolutePath($path) ? $path : "{$directory}/{$path}";

            if (!file_exists($fullPath) && !is_link($fullPath))
            {
                throw new BadArgumentException(
                    "{$methodName}: {$path} is in \${$parameterName}, but there's nothing there."
                );
            }

            $absolutePath = self::absolutePathKeepingSymlinks($fullPath);
            $relativePath = null;

            foreach ([$directoryAsGiven, $directoryResolved] as $base)
            {
                if ($relativePath === null && str_starts_with($absolutePath, rtrim($base, "/") . "/"))
                {
                    $relativePath = substr($absolutePath, strlen(rtrim($base, "/")) + 1);
                }
            }

            if ($relativePath === null || $relativePath === "")
            {
                throw new BadArgumentException(
                    "{$methodName}: {$path} is in \${$parameterName}, but isn't inside {$directory}."
                );
            }

            $relativePaths[$relativePath] = $relativePath;
        }

        return array_values($relativePaths);
    }


    /**
     * Run chown() or chgrp()'s change, after the checks they share, and throw with the reason if it fails.
     * @param string $methodName - "chown" or "chgrp", for the messages.
     * @param string $path - the file or directory being changed.
     * @param string $newOwner - who it's being given to, for the messages, e.g. "user www-data".
     * @param bool $followSymlinks - whether a symlink's target is being changed, rather than the symlink.
     * @param \Closure $change - makes the change, returning whether it worked.
     * @throws FileDoesNotExistException
     * @throws UnsupportedPlatformException
     * @throws FilesystemException
     */
    private static function changeOwnership(
        string $methodName,
        string $path,
        string $newOwner,
        bool $followSymlinks,
        \Closure $change
    ): void
    {
        if (PHP_OS_FAMILY === "Windows")
        {
            throw new UnsupportedPlatformException("{$methodName}: PHP can't change who owns a file on Windows.");
        }

        if (!file_exists($path) && !is_link($path))
        {
            throw new FileDoesNotExistException("{$methodName}: there is nothing at {$path}.");
        }

        if ($followSymlinks && !file_exists($path))
        {
            throw new FileDoesNotExistException("{$methodName}: {$path} is a symlink to something that doesn't exist.");
        }

        $changed = Core::runCapturingWarning($change, $warning);

        # PHP caches who owns a file, so clear it, for anything that checks straight afterwards.
        clearstatcache(true, $path);

        if ($changed !== true)
        {
            $reason = $warning ?? "unknown error";
            throw new FilesystemException("{$methodName}: failed to give {$path} to {$newOwner}: {$reason}");
        }
    }


    /**
     * Remove directories as a best effort, while cleaning up after something else has failed, so that a
     * failure to remove them doesn't replace the original error.
     *
     * @param array<string> $directories - the directories to remove. Any that don't exist are skipped.
     *
     * @return array<string> - the directories that couldn't be removed, which is empty if they all were.
     */
    private static function removeDirectoriesQuietly(array $directories): array
    {
        $leftBehind = [];

        foreach ($directories as $directory)
        {
            if (is_dir($directory))
            {
                try
                {
                    self::deleteDir($directory);
                }
                catch (CoreLibsException $e)
                {
                    $leftBehind[] = $directory;
                }
            }
        }

        return $leftBehind;
    }


    /**
     * Decide whether a recursive listing should go into a directory it has found.
     * @param string $entryPath - the directory found (which may be a symlink to one).
     * @param bool $recursive - whether the listing is recursive at all.
     * @param bool $followSymlinks - whether to go into symlinks to directories.
     * @param array $ancestors - the real paths of the directories the listing is already inside.
     * @return bool - true to go into it.
     */
    private static function shouldGoInto(
        string $entryPath,
        bool $recursive,
        bool $followSymlinks,
        array $ancestors
    ): bool
    {
        # A symlink back up to a directory the listing is already inside would go round in circles.
        return (
               $recursive
            && (!is_link($entryPath) || $followSymlinks)
            && !in_array(realpath($entryPath), $ancestors, true)
        );
    }


    /**
     * Build the value for a Content-Disposition header, in the standard way (RFC 6266), so that any
     * filename works. This gives two versions of the filename: a quoted, ASCII-only fallback for
     * very old clients, and the exact filename, percent-encoded as UTF-8, which all current
     * browsers use. E.g. attachment; filename="r_sum_.pdf"; filename*=UTF-8''r%C3%A9sum%C3%A9.pdf
     *
     * @param bool $asAttachment - true for "attachment" (download), false for "inline" (display in
     * the browser).
     *
     * @param string $filename - the filename the browser should use.
     *
     * @return string - the value for the Content-Disposition header.
     */
    private static function buildContentDisposition(bool $asAttachment, string $filename): string
    {
        # Remove newlines and other control characters, as PHP refuses to send a header containing a newline, and
        # would drop the whole header (and thus the filename).
        $cleanFilename = preg_replace('/[\x00-\x1F\x7F]/', '', $filename);

        # The fallback must be plain ASCII, so replace anything else with an underscore. Do this per character if the
        # filename is valid UTF-8 (so "é" becomes one underscore), otherwise per byte.
        $asciiFallback = preg_replace('/[^\x20-\x7E]/u', '_', $cleanFilename)
            ?? preg_replace('/[^\x20-\x7E]/', '_', $cleanFilename);

        # Inside the quotes, backslashes and double quotes must be escaped.
        $quotedFallback = '"' . addcslashes($asciiFallback, '"\\') . '"';

        $type = ($asAttachment) ? "attachment" : "inline";
        $contentDisposition = "{$type}; filename={$quotedFallback}; filename*=UTF-8''" . rawurlencode($cleanFilename);
        return $contentDisposition;
    }


    /**
     * Check whether a string is valid UTF-8, without needing the mbstring extension. This uses
     * PCRE, which is always part of PHP, and rejects the same things that mb_check_encoding() does,
     * such as overlong encodings, surrogates, and code points above U+10FFFF.
     *
     * @param string $bytes - the bytes to check.
     *
     * @return bool - true if the bytes are valid UTF-8 (an empty string is), false if not.
     */
    private static function isValidUtf8(string $bytes): bool
    {
        # With the u modifier, preg_match() returns false instead of matching if the subject isn't valid UTF-8.
        $isValid = (preg_match('//u', $bytes) === 1);
        return $isValid;
    }


    /**
     * Get the bytes of a UTF-8 character that the provided bytes end part way through, if any. E.g.
     * if the bytes end with only the first of the two bytes that make up "é", that byte is
     * returned. This only looks at the start of the last character, so it does not check whether
     * the bytes are valid UTF-8.
     *
     * @param string $bytes - the bytes to check the end of.
     *
     * @return string - the bytes of the unfinished character at the end (at most 3), or an empty
     * string if the bytes don't end part way through a character.
     */
    private static function getUnfinishedUtf8Character(string $bytes): string
    {
        $unfinished = '';
        $numBytes = strlen($bytes);
        $hasFoundStart = false;

        # A UTF-8 character is at most 4 bytes long, so an unfinished one is at most 3 bytes. Walk backwards over
        # those, looking for the byte that starts the last character (continuation bytes are 10xxxxxx).
        for ($distanceFromEnd = 1; !$hasFoundStart && $distanceFromEnd <= min(3, $numBytes); $distanceFromEnd++)
        {
            $byte = ord($bytes[$numBytes - $distanceFromEnd]);

            if (($byte & 0xC0) !== 0x80)
            {
                $hasFoundStart = true;

                # The start byte tells us how long the character should be: 11110xxx = 4, 1110xxxx = 3, 110xxxxx = 2.
                $expectedLength = match (true) {
                    $byte >= 0xF0 => 4,
                    $byte >= 0xE0 => 3,
                    $byte >= 0xC0 => 2,
                    default => 1,
                };

                if ($expectedLength > $distanceFromEnd)
                {
                    $unfinished = substr($bytes, -$distanceFromEnd);
                }
            }
        }

        return $unfinished;
    }


    /**
     * Walk through everything in a directory, in an order that can be deleted (each directory's
     * contents before the directory itself), going into subdirectories, and passing each thing to
     * handleForDeletion(). See deleteDir() for how symlinks are handled. This is run twice (see
     * checkThenDelete()): once to check that everything can be deleted, and then to delete it, so
     * that no list of everything has to be kept in between. Stops once there are 100 problems.
     *
     * @param string $dir - the directory whose contents to walk through.
     *
     * @param string $realDir - the real path of $dir (with symlinks resolved), used to spot
     * symlinks pointing "up".
     *
     * @param bool $followSymlinks - whether to follow symlinks, deleting what they point to as well
     * as the links.
     *
     * @param array{isDeleting: bool, dir: string} $pass - which pass this is (see
     * handleForDeletion()).
     *
     * @param array $problems - the list of FileDeletionProblem objects found so far, which this
     * adds to.
     *
     * @param array $planned - with $followSymlinks, real paths => true, for everything already
     * handled, which this adds to, so nothing is handled twice.
     *
     * @return void
     *
     * @throws FilesystemException - if a directory that could be listed can't be opened after all,
     * or (when deleting) something couldn't be deleted.
     */
    private static function walkForDeletion(
        string $dir,
        string $realDir,
        bool $followSymlinks,
        array $pass,
        array &$problems,
        array &$planned
    ): void
    {
        # Check the count before every addition, and before going into each subdirectory, so the list never goes over
        # MAX_DELETION_PROBLEMS, and nothing more is looked at once it is full.
        if (count($problems) < self::MAX_DELETION_PROBLEMS)
        {
            # A directory has to be listed (readable) and opened (executable) to find and delete what's in it.
            if (!self::canListDirectory($dir))
            {
                $problems[] = new FileDeletionProblem($dir, $dir, FileDeletionProblemEnum::DIRECTORY_NOT_LISTABLE);
            }
            else
            {
                $entries = self::readDirectoryEntries($dir);

                for ($i = 0; $i < count($entries) && count($problems) < self::MAX_DELETION_PROBLEMS; $i++)
                {
                    $path = "{$dir}/{$entries[$i]}";

                    if (is_link($path))
                    {
                        # realpath() follows the link, and is false if it is broken.
                        $target = $followSymlinks ? realpath($path) : false;

                        # Only remove the link itself if not following links, it is broken, what it points to is
                        # already being deleted, or it points "up" to a directory that contains it (which would
                        # otherwise loop, or delete the directories the link is in).
                        $followLink = (
                               $target !== false
                            && !isset($planned[$target])
                            && !(is_dir($target) && self::isWithinDirectory($realDir, $target))
                        );

                        if ($followLink)
                        {
                            $planned[$target] = true;

                            if (is_dir($target))
                            {
                                self::walkForDeletion($target, $target, true, $pass, $problems, $planned);
                                self::handleForDeletion(FileDeletionOperationEnum::RMDIR, $target, $pass, $problems);
                            }
                            else
                            {
                                self::handleForDeletion(FileDeletionOperationEnum::UNLINK, $target, $pass, $problems);
                            }
                        }

                        self::handleForDeletion(FileDeletionOperationEnum::UNLINK, $path, $pass, $problems);
                    }
                    else
                    {
                        # When following links, a symlink may already have led to this, in which case it was handled
                        # then. Without following them, nothing can be reached twice, so nothing is remembered, which
                        # keeps the memory used the same however many things there are.
                        $realPath = $followSymlinks ? realpath($path) : "{$realDir}/{$entries[$i]}";

                        if (!$followSymlinks || !isset($planned[$realPath]))
                        {
                            if ($followSymlinks)
                            {
                                $planned[$realPath] = true;
                            }

                            if (is_dir($path))
                            {
                                self::walkForDeletion(
                                    $path,
                                    $realPath,
                                    $followSymlinks,
                                    $pass,
                                    $problems,
                                    $planned
                                );

                                self::handleForDeletion(FileDeletionOperationEnum::RMDIR, $path, $pass, $problems);
                            }
                            else
                            {
                                self::handleForDeletion(FileDeletionOperationEnum::UNLINK, $path, $pass, $problems);
                            }
                        }
                    }
                }
            }
        }
    }


    /**
     * Handle one thing found by walkForDeletion(): when checking, check it can be deleted from its
     * directory, and when deleting, delete it.
     *
     * @param FileDeletionOperationEnum $operation - UNLINK for a file or symlink, or RMDIR for a
     * directory (once it is empty).
     *
     * @param string $path - the thing to delete.
     *
     * @param array{isDeleting: bool, dir: string} $pass - whether this is the pass that deletes, and
     * the directory being deleted or emptied, for the message.
     *
     * @param array $problems - when checking, the list of FileDeletionProblem objects found so far,
     * which this adds to.
     *
     * @return void
     *
     * @throws FilesystemException - when deleting, if it couldn't be deleted, despite the checks.
     */
    private static function handleForDeletion(
        FileDeletionOperationEnum $operation,
        string $path,
        array $pass,
        array &$problems
    ): void
    {
        if ($pass['isDeleting'])
        {
            # Suppress the warnings, as we throw an exception instead. match() throws an UnhandledMatchError for a case
            # it doesn't handle, rather than guessing.
            $deleted = match ($operation) {
                FileDeletionOperationEnum::UNLINK => self::unlinkFileOrSymlink($path),
                FileDeletionOperationEnum::RMDIR => @rmdir($path),
            };

            if (!$deleted)
            {
                throw new FilesystemException(
                    "Failed to delete {$path}, despite checking it could be (e.g. it is immutable, or on a read-only " .
                    "filesystem), so some of {$pass['dir']} may already have been deleted."
                );
            }
        }
        elseif (count($problems) < self::MAX_DELETION_PROBLEMS)
        {
            # Stop adding problems once the list is full, as a directory's own check comes after its contents', so
            # could otherwise take the list over the limit.
            self::findDeletionProblem(dirname($path), $path, $problems);
        }
    }


    /**
     * Throw a DirectoryNotDeletableException if anything was found that can't be deleted.
     * @param string $dir - the directory being deleted or emptied, for the message.
     * @param array $problems - the FileDeletionProblem objects found.
     * @return void
     * @throws DirectoryNotDeletableException - if there are any problems.
     */
    private static function throwIfDeletionProblems(string $dir, array $problems): void
    {
        $maxProblems = self::MAX_DELETION_PROBLEMS;

        if (count($problems) > 0)
        {
            # Keep the message short, giving the first problem as an example. getProblems() has them all.
            $countText = (count($problems) >= $maxProblems)
                ? "{$maxProblems} or more (stopped counting at {$maxProblems}) things"
                : count($problems) . " thing(s)";

            throw new DirectoryNotDeletableException(
                "Can't delete {$dir}, as {$countText} in it can't be deleted (e.g. " .
                self::describeDeletionProblem($problems[0]) . "), so nothing was deleted. Call getProblems() on " .
                "this exception for the full list.",
                $problems
            );
        }
    }


    /**
     * Check that everything can be deleted, and only then delete it, for deleteDir() and emptyDir(),
     * by walking through it twice: once only checking, and then deleting as it goes. Nothing is kept
     * between the two, so the memory used doesn't grow with how many things there are (apart from,
     * with $followSymlinks, the real paths of what was handled). Things can still change between the
     * two walks, as they could between checking and deleting anyway.
     *
     * @param string $dir - the directory being deleted or emptied, as given, for the messages.
     *
     * @param string $realDir - its real path.
     *
     * @param \Closure $walk - walks through everything to delete, given the pass, the problems found
     * so far, and the real paths handled so far (see walkForDeletion()).
     *
     * @return void
     *
     * @throws DirectoryNotDeletableException - if anything can't be deleted. Nothing is deleted.
     *
     * @throws FilesystemException - if deleting something still failed part way through, despite
     * the checks.
     */
    private static function checkThenDelete(string $dir, string $realDir, \Closure $walk): void
    {
        $problems = [];
        $planned = [$realDir => true];
        $walk(['isDeleting' => false, 'dir' => $dir], $problems, $planned);
        self::throwIfDeletionProblems($dir, $problems);

        # The second walk starts afresh, as the first one's record of what was handled would skip everything.
        $unused = [];
        $handled = [$realDir => true];
        $walk(['isDeleting' => true, 'dir' => $dir], $unused, $handled);
    }


    /**
     * Describe why something can't be deleted, for an exception message.
     * @param FileDeletionProblem $problem - the problem to describe.
     * @return string - the description, e.g. "/x/a.txt, as /x can't be written to".
     */
    private static function describeDeletionProblem(FileDeletionProblem $problem): string
    {
        $path = $problem->path;
        $dir = $problem->directory;

        return match ($problem->reason) {
            FileDeletionProblemEnum::DIRECTORY_NOT_LISTABLE => "{$path} can't be listed",
            FileDeletionProblemEnum::DIRECTORY_NOT_WRITABLE => "{$path}, as {$dir} can't be written to",
            FileDeletionProblemEnum::NOT_OWNED_IN_STICKY_DIRECTORY => "{$path}, as {$dir} is sticky and it isn't ours",
            FileDeletionProblemEnum::READ_ONLY_ON_WINDOWS => "{$path}, as it is read-only (on Windows)",
        };
    }


    /**
     * Check whether a file can be opened for writing, without changing it (it is opened without being
     * cut short, and closed straight away), for when is_writable() can't be trusted (see
     * findDeletionProblem()).
     *
     * @param string $path - the file.
     *
     * @return bool - true if it could be opened for writing.
     */
    private static function canOpenForWriting(string $path): bool
    {
        # Suppress the warning, as failing just means it can't be written to.
        $handle = @fopen($path, "r+");
        $canOpen = ($handle !== false);

        if ($handle !== false)
        {
            fclose($handle);
        }

        return $canOpen;
    }


    /**
     * Add a FileDeletionProblem to $problems if something can't be deleted from its directory.
     * Deleting something needs its directory to be writable and executable, and in a "sticky"
     * directory (e.g. /tmp), it also needs the current user to own it or the directory (or be
     * root).
     *
     * @param string $parentDir - the directory that $path is in.
     *
     * @param string $path - the thing that would be deleted.
     *
     * @param array $problems - the list of FileDeletionProblem objects found so far, which this
     * adds to.
     *
     * @return void
     */
    private static function findDeletionProblem(string $parentDir, string $path, array &$problems): void
    {
        # is_writable() can be false on Windows for a file that can be written to (e.g. one in WSL, reached through
        # \\wsl.localhost), so check by opening it for writing, which changes nothing, before calling it read-only.
        $isReadOnlyOnWindows = (
               PHP_OS_FAMILY === "Windows"
            && is_file($path)
            && !is_link($path)
            && !is_writable($path)
            && !self::canOpenForWriting($path)
        );

        if (!self::canWriteToDirectory($parentDir) || !self::canEnterDirectory($parentDir))
        {
            $problems[] = new FileDeletionProblem($path, $parentDir, FileDeletionProblemEnum::DIRECTORY_NOT_WRITABLE);
        }
        elseif ($isReadOnlyOnWindows)
        {
            # Windows won't delete a read-only file, whatever its directory allows.
            $problems[] = new FileDeletionProblem($path, $path, FileDeletionProblemEnum::READ_ONLY_ON_WINDOWS);
        }
        elseif ((fileperms($parentDir) & 01000) !== 0 && function_exists('posix_geteuid'))
        {
            # In a sticky directory, only the owner of a file, the owner of the directory, or root can delete it.
            # Without the posix extension the current user can't be found, so this is left for the delete to find.
            $userId = posix_geteuid();
            $stats = @lstat($path);
            $ownerId = ($stats !== false) ? $stats['uid'] : null;
            $ownsEnough = $userId === 0 || $ownerId === $userId || fileowner($parentDir) === $userId;

            if (!$ownsEnough)
            {
                $problems[] = new FileDeletionProblem(
                    $path,
                    $parentDir,
                    FileDeletionProblemEnum::NOT_OWNED_IN_STICKY_DIRECTORY
                );
            }
        }
    }


    /**
     * Check whether a path is in one of the absolute forms of a Windows path (see isAbsolutePath()),
     * whatever system this is running on.
     *
     * @param string $path - the path to check.
     *
     * @return bool - true if it starts with a drive letter and a slash, or with "\".
     */
    private static function isWindowsAbsolutePath(string $path): bool
    {
        return str_starts_with($path, "\\") || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }

    /**
     * Make a path absolute without resolving its symlinks, for getDirectories(), getDirContents(),
     * emptyDir() and deleteDir(), so the paths they give back are the ones the caller used. A
     * relative path is taken from the current directory. On Windows, a UNC path (e.g.
     * "\\wsl.localhost\Ubuntu\home", for WSL's files) is already absolute, and ".." never goes
     * above its share. "." parts and repeated or trailing slashes are removed. A ".." goes up a
     * part, unless what it goes up from is a symlink: the system goes up from the link's target
     * instead, so that part is resolved first, to keep the path pointing at the same place.
     *
     * @param string $path - the path, which must exist.
     *
     * @return string - the absolute path.
     */
    private static function absolutePathKeepingSymlinks(string $path): string
    {
        # Use "/" throughout, which Windows accepts too, so there is one separator to deal with.
        $toSlashes = function (string $text): string {
            return (PHP_OS_FAMILY === "Windows") ? str_replace("\\", "/", $text) : $text;
        };

        $onWindows = PHP_OS_FAMILY === "Windows";
        $workingDirectory = $toSlashes(getcwd());
        $slashed = $toSlashes($path);
        $drive = (preg_match('#^[A-Za-z]:#', $workingDirectory) === 1) ? substr($workingDirectory, 0, 2) : "";
        $isUnc = $onWindows && str_starts_with($slashed, "//");

        # A path from the root of the current drive (only on Windows, e.g. "/data") gets the drive, and a relative one
        # is taken from the current directory. A UNC path (e.g. "//wsl.localhost/Ubuntu/home") is already absolute.
        $full = match (true) {
            $isUnc || preg_match('#^[A-Za-z]:/#', $slashed) === 1 => $slashed,
            str_starts_with($slashed, "/") => $onWindows ? $drive . $slashed : $slashed,
            default => "{$workingDirectory}/{$slashed}",
        };

        # The root, which ".." can't go above: "" for "/", a drive (e.g. "C:"), or on Windows, a UNC path's server and
        # share (e.g. "//wsl.localhost/Ubuntu"). Then each part is added on. Neither ever ends with "/".
        $uncRoot = $onWindows && preg_match('#^//[^/]+/[^/]+#', $full, $uncMatch) === 1 ? $uncMatch[0] : "";

        $root = match (true) {
            $uncRoot !== "" => $uncRoot,
            preg_match('#^[A-Za-z]:/#', $full) === 1 => substr($full, 0, 2),
            default => "",
        };

        $absolute = $root;
        $parts = explode("/", substr($full, strlen($root)));

        $goUp = function (string $current) use ($toSlashes): string {
            return rtrim($toSlashes(dirname($current)), "/");
        };

        foreach ($parts as $part)
        {
            if ($part === ".." && $absolute !== $root && is_link($absolute))
            {
                # The system goes up from where the link leads, so follow it first.
                $absolute = $goUp(rtrim($toSlashes(realpath($absolute)), "/"));
            }
            elseif ($part === "..")
            {
                $absolute = ($absolute === $root) ? $absolute : $goUp($absolute);
            }
            elseif ($part !== "" && $part !== ".")
            {
                $absolute = "{$absolute}/{$part}";
            }
        }

        # "/" and a drive on their own need their slash back. A UNC share doesn't need one.
        return ($absolute === $root && $uncRoot === "") ? "{$absolute}/" : $absolute;
    }


    /**
     * Read the entries of a directory being listed by getDirectories() or getDirContents().
     *
     * @param string $directory - the directory to read.
     *
     * @param bool $isSubdirectory - false for the directory the listing was asked for, which must
     * always be read, and true for one gone into with $recursive.
     *
     * @param bool $skipUnreadable - whether to give no entries for a subdirectory that can't be read,
     * rather than throwing.
     *
     * @return array<string> - the names of the entries, without "." and "..".
     *
     * @throws FilesystemException - if the directory can't be read (unless it is a subdirectory, and
     * $skipUnreadable is true).
     */
    private static function readListedDirectory(string $directory, bool $isSubdirectory, bool $skipUnreadable): array
    {
        $entries = [];

        try
        {
            $entries = self::readDirectoryEntries($directory);
        }
        catch (FilesystemException $e)
        {
            if (!$isSubdirectory)
            {
                throw $e;
            }
            elseif (!$skipUnreadable)
            {
                throw new FilesystemException(
                    "Failed to open {$directory}, e.g. because it can't be read, so the list would be incomplete. " .
                    "Pass \$skipUnreadable as true to leave out what can't be read instead.",
                    0,
                    $e
                );
            }
        }

        return $entries;
    }


    /**
     * Read the names of the entries in a directory, apart from "." and "..".
     * @param string $directory - the directory to read.
     * @return array<string> - the names, in the order the system gives them.
     * @throws FilesystemException - if the directory can't be opened.
     */
    private static function readDirectoryEntries(string $directory): array
    {
        # Suppress the warning, as we throw an exception instead.
        $handle = @opendir($directory);

        if ($handle === false)
        {
            throw new FilesystemException("Failed to open the directory {$directory}, e.g. because it can't be read.");
        }

        # Read one at a time, rather than with scandir(), which also sorts them, as the order doesn't matter.
        $entries = [];

        while (($entry = readdir($handle)) !== false)
        {
            if ($entry !== "." && $entry !== "..")
            {
                $entries[] = $entry;
            }
        }

        closedir($handle);
        return $entries;
    }


    /**
     * Get the apparent size of a path with the du command, for getDirSize() on Linux, which is the
     * fastest way there. If du isn't available, or doesn't support --bytes (e.g. the BusyBox
     * version on Alpine), this adds the sizes up in PHP instead, which gives the same result.
     *
     * @param string $path - the file or directory.
     *
     * @return int - the total size in bytes.
     *
     * @throws FilesystemException - if adding the sizes up in PHP couldn't read a directory.
     */
    private static function getSizeWithDu(string $path): int
    {
        try
        {
            # Output looks like: "4096\t/path/to/dir"
            $output = Core::runCommand("du --bytes --summarize " . escapeshellarg($path) . " 2>/dev/null");
            $size = explode("\t", $output)[0];
            $bytes = ctype_digit($size) ? (int)$size : self::addUpSize($path);
        }
        catch (CommandFailedException $e)
        {
            # e.g. there is no du command.
            $bytes = self::addUpSize($path);
        }

        return $bytes;
    }


    /**
     * Add up the apparent size of a path and everything in it, for getDirSize(), in the same way as
     * du --bytes: each file and symlink counts its own size (from lstat(), so symlinks aren't
     * followed), a file with several hard links is only counted once, and directories themselves
     * count as nothing (their own size depends on the filesystem, not what is in them).
     *
     * @param string $path - the file or directory.
     *
     * @return int - the total size in bytes.
     *
     * @throws FilesystemException - if a directory in it couldn't be read.
     */
    private static function addUpSize(string $path): int
    {
        $total = 0;
        $counted = [];
        $toVisit = [$path];

        while (count($toVisit) > 0)
        {
            $current = array_pop($toVisit);
            $details = lstat($current);
            $key = "{$details['dev']}:{$details['ino']}";
            $isDirectory = is_dir($current) && !is_link($current);

            # A filesystem that gives every file an inode of 0 can't have hard links spotted, so count each one there.
            if (!$isDirectory && ($details['ino'] === 0 || !isset($counted[$key])))
            {
                $counted[$key] = true;
                $total += $details['size'];
            }

            if ($isDirectory)
            {
                foreach (self::readDirectoryEntries($current) as $entry)
                {
                    $toVisit[] = "{$current}/{$entry}";
                }
            }
        }

        return $total;
    }


    /**
     * Remove a file or a symlink, including a symlink to a directory on Windows, which unlink()
     * alone can't remove there (see removeSymlink()). This returns whether it worked rather than
     * throwing, for code that reports failures itself.
     *
     * @param string $path - the file or symlink to remove.
     *
     * @return bool - true if it was removed.
     */
    private static function unlinkFileOrSymlink(string $path): bool
    {
        # Suppress the warnings, as the caller reports the failure. On Windows, a symlink to a directory can only be
        # removed with rmdir(), which never removes a real directory here, as $path is a symlink.
        return @unlink($path) || (PHP_OS_FAMILY === "Windows" && is_link($path) && @rmdir($path));
    }
}
