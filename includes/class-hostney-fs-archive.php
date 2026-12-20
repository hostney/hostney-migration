<?php
/**
 * Hostney Migration - Fast transfer: the site's files packed into parts (1.0.8)
 *
 * Copying files one request at a time costs a WordPress start-up per file, and
 * a site with tens of thousands of small files spent hours on that alone. Here
 * the files are packed into a compressed archive a part at a time: Hostney asks
 * for the next part, downloads it in signed chunks like any file, and deletes
 * it before asking for the one after. Only one part exists on this server at a
 * time, so it needs room for one part - never for a copy of the whole site.
 *
 * A part is a tar archive (POSIX ustar, with a pax record for any name that
 * does not fit), gzip-compressed when the zlib extension is there. Each build
 * walks the site in the same order as the paged file list (Hostney_FS_Export::
 * scan_page()), strictly after the cursor Hostney sends, so a part never repeats
 * or skips a file another part holds.
 *
 * Left out of the parts, and copied file by file as before: files larger than
 * MAX_FILE_BYTES, and any file that changed while it was being packed (listed
 * in the answer's `changed`, so Hostney asks for it again).
 *
 * The parts hold wp-config.php and everything else in the site, so they are
 * kept out of reach: in a folder with a random name, outside the WordPress
 * folder when PHP may write there, with deny rules for Apache and IIS and an
 * empty index.php for everything else. The folder is removed when Hostney is
 * done, when the connection ends for any reason, when the plugin is
 * deactivated, and by WP-Cron once nothing has asked for a part for a while.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Hostney_FS_Archive {

    /**
     * Option holding the absolute path of this site's part folder.
     */
    const DIR_OPTION = 'hostney_migration_archive_dir';

    /**
     * Option holding when the last part was built (Unix time).
     */
    const USED_OPTION = 'hostney_migration_archive_used';

    /**
     * WP-Cron hook that removes a part folder nothing asks for any more.
     */
    const SWEEP_HOOK = 'hostney_migration_archive_sweep';

    /**
     * The part folder's name starts with this, then 32 random hex characters.
     */
    const DIR_PREFIX = 'hostney-migration-';

    /**
     * A file larger than this is not packed: it is copied on its own, in
     * chunks Hostney can resume at any offset.
     */
    const MAX_FILE_BYTES = 67108864; // 64 MB

    /**
     * Bytes of files per part: the default, and the bounds a caller may ask for.
     */
    const PART_BYTES_DEFAULT = 134217728; // 128 MB
    const PART_BYTES_MIN     = 4194304;   // 4 MB
    const PART_BYTES_MAX     = 536870912; // 512 MB

    /**
     * Most bytes one raw chunk of a part may carry (POST /fs/archive/read with
     * raw: true). Sent from the file as it is read, never held whole in memory.
     */
    const RAW_READ_MAX = 33554432; // 32 MB

    /**
     * Seconds a build may spend before it closes the part. Well under the
     * timeouts of the proxies sites sit behind (Cloudflare gives up after 100).
     */
    const PART_SECONDS = 20;

    /**
     * Room kept free beside a part, so building one never fills the disk.
     */
    const FREE_SPACE_MARGIN = 16777216; // 16 MB

    /**
     * gzip level: the fastest. Shared hosts are short of CPU, and images and
     * archives - most of a site's bytes - do not get smaller at any level.
     */
    const GZIP_LEVEL = 1;

    /**
     * Entries the file walk hands over at a time while a part is built.
     */
    const WALK_BATCH = 500;

    /**
     * Paths named in `changed`, at most.
     */
    const MAX_CHANGED_PATHS = 1000;

    /**
     * Bytes read from a file at a time while it is packed.
     */
    const COPY_BYTES = 1048576;

    /**
     * A part folder untouched for this long is removed by the sweep.
     */
    const STALE_SECONDS = 7200;

    /**
     * Can this server build parts? Plain file functions and a hash are all it
     * needs; zlib only makes the parts smaller.
     *
     * @return bool
     */
    public static function available() {
        return function_exists( 'random_bytes' )
            && function_exists( 'hash_file' )
            && function_exists( 'fopen' )
            && ( '' !== self::writable_parent() );
    }

    /**
     * How parts are compressed on this server.
     *
     * @return string 'gzip' or 'none'
     */
    public static function compression() {
        return function_exists( 'gzopen' ) ? 'gzip' : 'none';
    }

    /**
     * Whether a folder name is a part folder. The file list and the size
     * estimate leave it out (Hostney_FS_Export::skip_directory()), so a part is
     * never packed into the next one.
     *
     * @param string $name
     * @return bool
     */
    public static function is_part_dir_name( $name ) {
        return 1 === preg_match( '/^' . preg_quote( self::DIR_PREFIX, '/' ) . '[a-f0-9]{32}$/', (string) $name );
    }

    /**
     * Build the next part.
     *
     * @param string $cursor    '' for the first part, then the previous answer's next_cursor.
     * @param int    $max_bytes Bytes of files to pack, at most.
     * @return array|WP_Error
     */
    public function build_part( $cursor, $max_bytes ) {
        // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- a part is bounded by PART_SECONDS; this only lifts a shorter host default
        @set_time_limit( 120 );

        $started   = microtime( true );
        $deadline  = $started + self::PART_SECONDS;
        $max_bytes = max( self::PART_BYTES_MIN, min( self::PART_BYTES_MAX, intval( $max_bytes ) ) );

        $dir = self::part_dir( true );
        if ( '' === $dir ) {
            return new WP_Error( 'archive_unavailable', __( 'This server has no folder the plugin may write parts to.', 'hostney-migration' ), array( 'status' => 507 ) );
        }

        // One part at a time: whatever an earlier build left is gone first.
        self::remove_parts( $dir );

        // Never fill the disk. When PHP may not ask (disable_functions), the
        // write itself tells: a short write ends the build below.
        if ( function_exists( 'disk_free_space' ) ) {
            $free = @disk_free_space( $dir );
            if ( false !== $free ) {
                $room = (int) floor( $free ) - self::FREE_SPACE_MARGIN;
                if ( $room < self::PART_BYTES_MIN ) {
                    return self::no_space();
                }
                $max_bytes = min( $max_bytes, $room );
            }
        }

        update_option( self::USED_OPTION, time(), false );
        self::schedule_sweep();

        $id          = bin2hex( random_bytes( 8 ) );
        $compression = self::compression();
        $final       = $dir . '/' . self::part_file_name( $id, $compression );
        $temp        = $final . '.tmp';

        $out = 'gzip' === $compression
            ? @gzopen( $temp, 'wb' . self::GZIP_LEVEL )
            : @fopen( $temp, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a streamed archive; WP_Filesystem cannot append in pieces
        if ( ! $out ) {
            return self::no_space();
        }

        $fs      = new Hostney_FS_Export();
        $files   = 0;
        $bytes   = 0;
        $changed = array();
        $after   = '' === $cursor ? '' : (string) $cursor;
        $done    = false;

        try {
            for ( ;; ) {
                $page = $fs->scan_page( $after, self::WALK_BATCH );
                if ( is_wp_error( $page ) ) {
                    self::close( $out, $compression );
                    self::unlink( $temp );
                    return $page;
                }

                $stopped = false;
                foreach ( $page['files'] as $entry ) {
                    $is_file = 'file' === $entry['type'];
                    $size    = $is_file ? (int) $entry['size'] : 0;

                    // A file that would take the part over its bytes ends the part
                    // BEFORE it (the next part starts with it) - unless the part is
                    // still empty: then it is left to the copy file by file, or no
                    // part could ever hold it.
                    if ( $is_file && $size <= self::MAX_FILE_BYTES && $files > 0 && $bytes + $size > $max_bytes ) {
                        $stopped = true;
                        break;
                    }

                    $after = $entry['path'];

                    if ( ! $is_file || $size > self::MAX_FILE_BYTES || $size > $max_bytes ) {
                        continue;
                    }

                    $packed = $this->pack_file( $out, $compression, $entry );
                    if ( null === $packed ) {
                        // Could not open it: Hostney asks for it on its own later.
                        continue;
                    }

                    $files++;
                    $bytes += $size;
                    if ( ! $packed && count( $changed ) < self::MAX_CHANGED_PATHS ) {
                        $changed[] = $entry['path'];
                    }

                    if ( $bytes >= $max_bytes || microtime( true ) >= $deadline ) {
                        $stopped = true;
                        break;
                    }
                }

                if ( $stopped ) {
                    break;
                }
                if ( $page['done'] ) {
                    $done = true;
                    break;
                }
                $after = $page['next_cursor'];
                if ( microtime( true ) >= $deadline ) {
                    break;
                }
            }

            // The end of a tar archive: two empty blocks.
            self::write( $out, $compression, str_repeat( "\0", 1024 ) );
        } catch ( RuntimeException $e ) {
            self::close( $out, $compression );
            self::unlink( $temp );
            return self::no_space();
        }

        if ( ! self::close( $out, $compression ) || ! @rename( $temp, $final ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- within the plugin's own folder
            self::unlink( $temp );
            return self::no_space();
        }
        @chmod( $final, 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod

        $size = @filesize( $final );
        $hash = @hash_file( 'sha256', $final );
        if ( false === $size || false === $hash ) {
            self::unlink( $final );
            return new WP_Error( 'archive_unreadable', __( 'The part could not be read back.', 'hostney-migration' ), array( 'status' => 500 ) );
        }

        return array(
            'success'     => true,
            'part'        => array(
                'id'          => $id,
                'size'        => $size,
                'sha256'      => $hash,
                'compression' => $compression,
                'files'       => $files,
                'bytes'       => $bytes,
            ),
            'done'        => $done,
            'next_cursor' => $done ? '' : $after,
            'changed'     => $changed,
            'seconds'     => round( microtime( true ) - $started, 2 ),
        );
    }

    /**
     * Read a chunk of the current part. The same answer as a file chunk
     * (Hostney_FS_Export::read_chunk()).
     *
     * @param string $id     The part's id from build_part().
     * @param int    $offset
     * @param int    $length
     * @return array|WP_Error
     */
    public function read_part( $id, $offset, $length ) {
        $path = self::part_path( $id );
        if ( is_wp_error( $path ) ) {
            return $path;
        }

        $size = filesize( $path );
        if ( $offset < 0 ) {
            $offset = 0;
        }
        if ( $offset >= $size ) {
            return array(
                'success'   => true,
                'data'      => '',
                'offset'    => $offset,
                'length'    => 0,
                'file_size' => $size,
                'checksum'  => '',
            );
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- byte-offset reads; WP_Filesystem has none
        $handle = fopen( $path, 'rb' );
        if ( ! $handle ) {
            return new WP_Error( 'open_failed', __( 'Failed to open file.', 'hostney-migration' ), array( 'status' => 500 ) );
        }
        fseek( $handle, $offset );
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
        $data = fread( $handle, $length );
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose( $handle );

        if ( false === $data ) {
            return new WP_Error( 'read_failed', __( 'Failed to read file.', 'hostney-migration' ), array( 'status' => 500 ) );
        }

        return array(
            'success'   => true,
            'data'      => base64_encode( $data ),
            'offset'    => $offset,
            'length'    => strlen( $data ),
            'file_size' => $size,
            'checksum'  => md5( $data ),
        );
    }

    /**
     * Where a raw chunk of the current part lies, with the md5 of its bytes - what
     * Hostney_Migration::maybe_serve_raw_part() sends as headers before the bytes.
     *
     * @param string $id     The part's id from build_part().
     * @param int    $offset
     * @param int    $length
     * @return array|WP_Error { path, offset, length, size, checksum }
     */
    public function raw_range( $id, $offset, $length ) {
        $path = self::part_path( $id );
        if ( is_wp_error( $path ) ) {
            return $path;
        }

        $size   = filesize( $path );
        $offset = max( 0, intval( $offset ) );
        $length = $offset >= $size ? 0 : min( intval( $length ), $size - $offset );

        $checksum = '';
        if ( $length > 0 ) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- byte-offset reads; WP_Filesystem has none
            $handle = fopen( $path, 'rb' );
            if ( ! $handle ) {
                return new WP_Error( 'open_failed', __( 'Failed to open file.', 'hostney-migration' ), array( 'status' => 500 ) );
            }
            fseek( $handle, $offset );
            $context = hash_init( 'md5' );
            $hashed  = hash_update_stream( $context, $handle, $length );
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            fclose( $handle );
            if ( $hashed !== $length ) {
                return new WP_Error( 'read_failed', __( 'Failed to read file.', 'hostney-migration' ), array( 'status' => 500 ) );
            }
            $checksum = hash_final( $context );
        }

        return array(
            'path'     => $path,
            'offset'   => $offset,
            'length'   => $length,
            'size'     => $size,
            'checksum' => $checksum,
        );
    }

    /**
     * Send part bytes straight from the file, a piece at a time.
     *
     * @param string $path   A part file (from raw_range()).
     * @param int    $offset
     * @param int    $length
     */
    public static function send_range( $path, $offset, $length ) {
        if ( $length <= 0 ) {
            return;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streamed to the client
        $handle = fopen( $path, 'rb' );
        if ( ! $handle ) {
            return;
        }
        fseek( $handle, $offset );
        $left = $length;
        while ( $left > 0 ) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
            $data = fread( $handle, min( self::COPY_BYTES, $left ) );
            if ( false === $data || '' === $data ) {
                break;
            }
            echo $data; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the part's own bytes, sent as application/octet-stream
            $left -= strlen( $data );
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose( $handle );
    }

    /**
     * Delete the current part (Hostney has it), or the whole part folder.
     *
     * @param string $id  The part's id, or '' with $all.
     * @param bool   $all Remove the part folder.
     * @return array|WP_Error
     */
    public function drop( $id, $all ) {
        if ( $all ) {
            self::remove_dir();
            return array( 'success' => true );
        }

        $path = self::part_path( $id );
        if ( is_wp_error( $path ) ) {
            // Already gone is what was asked for.
            return 'archive_part_not_found' === $path->get_error_code() ? array( 'success' => true ) : $path;
        }
        self::unlink( $path );

        return array( 'success' => true );
    }

    /**
     * Remove the part folder and forget it. Runs when the connection ends for
     * any reason (Hostney_Auth::end_connection()), so a token that stops
     * working never leaves a copy of the site behind.
     */
    public static function remove_dir() {
        $dir = self::part_dir( false );
        if ( '' !== $dir ) {
            self::remove_parts( $dir );
            foreach ( array( '.htaccess', 'web.config', 'index.php' ) as $name ) {
                self::unlink( $dir . '/' . $name );
            }
            @rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
        }
        delete_option( self::DIR_OPTION );
        delete_option( self::USED_OPTION );
        wp_clear_scheduled_hook( self::SWEEP_HOOK );
    }

    /**
     * WP-Cron: remove a part folder nothing has asked for in STALE_SECONDS, or
     * look again later.
     */
    public static function sweep() {
        if ( '' === self::part_dir( false ) ) {
            return;
        }
        $used = intval( get_option( self::USED_OPTION, 0 ) );
        if ( time() - $used >= self::STALE_SECONDS || ! Hostney_Auth::has_connection() ) {
            self::remove_dir();
            return;
        }
        self::schedule_sweep();
    }

    /**
     * @return void
     */
    private static function schedule_sweep() {
        if ( ! wp_next_scheduled( self::SWEEP_HOOK ) ) {
            wp_schedule_single_event( time() + self::STALE_SECONDS, self::SWEEP_HOOK );
        }
    }

    /**
     * Pack one file: its header, then exactly the size the header states.
     *
     * @param resource $out
     * @param string   $compression
     * @param array    $entry A file list record.
     * @return bool|null True when packed as it was listed; false when it changed
     *                   while it was read (the part holds a damaged copy that
     *                   Hostney throws away); null when it could not be opened.
     * @throws RuntimeException When the part cannot be written.
     */
    private function pack_file( $out, $compression, $entry ) {
        $full_path = rtrim( ABSPATH, '/' ) . '/' . $entry['path'];

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streamed into the part
        $in = @fopen( $full_path, 'rb' );
        if ( ! $in ) {
            return null;
        }

        $size = (int) $entry['size'];
        $mode = octdec( (string) $entry['perms'] ) & 0777;

        self::write( $out, $compression, self::header( $entry['path'], $size, $mode, (int) $entry['mtime'] ) );

        $left  = $size;
        $whole = true;
        while ( $left > 0 ) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
            $data = fread( $in, min( self::COPY_BYTES, $left ) );
            if ( false === $data || '' === $data ) {
                break;
            }
            self::write( $out, $compression, $data );
            $left -= strlen( $data );
        }

        if ( $left > 0 ) {
            // Shorter than listed: fill to the stated size so the archive stays whole.
            $whole = false;
            while ( $left > 0 ) {
                $pad = min( self::COPY_BYTES, $left );
                self::write( $out, $compression, str_repeat( "\0", $pad ) );
                $left -= $pad;
            }
        } else {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
            $more = fread( $in, 1 );
            if ( false !== $more && '' !== $more ) {
                // Longer than listed: the part holds its start only.
                $whole = false;
            }
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose( $in );

        $tail = $size % 512;
        if ( 0 !== $tail ) {
            self::write( $out, $compression, str_repeat( "\0", 512 - $tail ) );
        }

        return $whole;
    }

    /**
     * The header block(s) of one file: a pax record first when the name does
     * not fit a ustar header (longer than 100 bytes, or not plain ASCII).
     *
     * @param string $name  Path relative to the WordPress folder.
     * @param int    $size
     * @param int    $mode
     * @param int    $mtime
     * @return string
     */
    private static function header( $name, $size, $mode, $mtime ) {
        $blocks = '';
        $short  = $name;

        if ( strlen( $name ) > 100 || 1 === preg_match( '/[^\x20-\x7e]/', $name ) ) {
            $record = self::pax_record( 'path', $name );
            $blocks .= self::ustar_block( 'PaxHeader', strlen( $record ), 0644, $mtime, 'x' );
            $blocks .= $record . str_repeat( "\0", ( 512 - strlen( $record ) % 512 ) % 512 );
            // The name the pax record replaces: anything printable that fits.
            $short = substr( preg_replace( '/[^\x20-\x7e]/', '_', $name ), 0, 100 );
        }

        return $blocks . self::ustar_block( $short, $size, $mode, $mtime, '0' );
    }

    /**
     * One pax record: "<length> <key>=<value>\n", where the length counts the
     * whole record, its own digits included.
     *
     * @param string $key
     * @param string $value
     * @return string
     */
    private static function pax_record( $key, $value ) {
        $body   = ' ' . $key . '=' . $value . "\n";
        $length = strlen( $body ) + 1;
        while ( strlen( (string) $length ) + strlen( $body ) !== $length ) {
            $length = strlen( (string) $length ) + strlen( $body );
        }
        return $length . $body;
    }

    /**
     * One 512-byte ustar header.
     *
     * @param string $name  At most 100 bytes.
     * @param int    $size
     * @param int    $mode
     * @param int    $mtime
     * @param string $type  '0' a file, 'x' a pax record.
     * @return string
     */
    private static function ustar_block( $name, $size, $mode, $mtime, $type ) {
        $block = str_pad( $name, 100, "\0" )
            . sprintf( '%07o', $mode & 0777 ) . "\0"
            . sprintf( '%07o', 0 ) . "\0"
            . sprintf( '%07o', 0 ) . "\0"
            . sprintf( '%011o', $size ) . "\0"
            . sprintf( '%011o', max( 0, $mtime ) ) . "\0"
            . '        '
            . $type
            . str_repeat( "\0", 100 )
            . "ustar\0" . '00'
            . str_repeat( "\0", 32 )
            . str_repeat( "\0", 32 )
            . str_repeat( "\0", 8 )
            . str_repeat( "\0", 8 )
            . str_repeat( "\0", 155 )
            . str_repeat( "\0", 12 );

        $sum = 0;
        for ( $i = 0; $i < 512; $i++ ) {
            $sum += ord( $block[ $i ] );
        }

        return substr_replace( $block, sprintf( '%06o', $sum ) . "\0 ", 148, 8 );
    }

    /**
     * @param resource $out
     * @param string   $compression
     * @param string   $data
     * @throws RuntimeException On a short write (disk or quota full).
     */
    private static function write( $out, $compression, $data ) {
        $length  = strlen( $data );
        $written = 'gzip' === $compression ? gzwrite( $out, $data ) : fwrite( $out, $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
        if ( $written !== $length ) {
            throw new RuntimeException( 'short write' );
        }
    }

    /**
     * @param resource $out
     * @param string   $compression
     * @return bool
     */
    private static function close( $out, $compression ) {
        return 'gzip' === $compression ? @gzclose( $out ) : @fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
    }

    /**
     * @return WP_Error
     */
    private static function no_space() {
        return new WP_Error(
            'archive_no_space',
            __( 'There is not enough free space on this server to build a part.', 'hostney-migration' ),
            array( 'status' => 507 )
        );
    }

    /**
     * @param string $id
     * @param string $compression
     * @return string
     */
    private static function part_file_name( $id, $compression ) {
        return 'part-' . $id . ( 'gzip' === $compression ? '.tar.gz' : '.tar' );
    }

    /**
     * The current part's path, by its id.
     *
     * @param mixed $id
     * @return string|WP_Error
     */
    private static function part_path( $id ) {
        if ( ! is_string( $id ) || 1 !== preg_match( '/^[a-f0-9]{16}$/', $id ) ) {
            return new WP_Error( 'invalid_part', __( 'Invalid part.', 'hostney-migration' ), array( 'status' => 400 ) );
        }
        $dir = self::part_dir( false );
        if ( '' !== $dir ) {
            foreach ( array( 'gzip', 'none' ) as $compression ) {
                $path = $dir . '/' . self::part_file_name( $id, $compression );
                if ( is_file( $path ) && ! is_link( $path ) ) {
                    return $path;
                }
            }
        }
        return new WP_Error( 'archive_part_not_found', __( 'This part is no longer on the server.', 'hostney-migration' ), array( 'status' => 404 ) );
    }

    /**
     * Delete every part file in the folder (finished or half-written).
     *
     * @param string $dir
     */
    private static function remove_parts( $dir ) {
        $names = @scandir( $dir );
        if ( false === $names ) {
            return;
        }
        foreach ( $names as $name ) {
            if ( 1 === preg_match( '/^part-[a-f0-9]{16}\.tar(\.gz)?(\.tmp)?$/', $name ) ) {
                self::unlink( $dir . '/' . $name );
            }
        }
    }

    /**
     * @param string $path
     */
    private static function unlink( $path ) {
        if ( is_file( $path ) || is_link( $path ) ) {
            @unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
        }
    }

    /**
     * This site's part folder: the one already made, or (with $create) a new
     * one. '' when there is none and none can be made.
     *
     * @param bool $create
     * @return string
     */
    private static function part_dir( $create ) {
        $stored = get_option( self::DIR_OPTION, '' );
        if ( is_string( $stored ) && '' !== $stored && self::is_part_dir_name( basename( $stored ) )
            && is_dir( $stored ) && ! is_link( $stored ) ) {
            return $stored;
        }
        if ( ! $create ) {
            return '';
        }

        foreach ( self::parent_candidates() as $parent ) {
            $dir = $parent . '/' . self::DIR_PREFIX . bin2hex( random_bytes( 16 ) );
            if ( ! @mkdir( $dir, 0700 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
                continue;
            }
            // Deny rules for the web servers that read them from the folder -
            // Apache and LiteSpeed (both access syntaxes), IIS - and an index
            // page against a listing. Nginx reads neither rule: where the folder
            // had to go into wp-content on an nginx server, what keeps a visitor
            // out is that the folder's name and each part's name are random
            // (128 and 64 bits).
            $guards = array(
                '.htaccess'  => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n",
                'web.config' => "<?xml version=\"1.0\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
                'index.php'  => "<?php\n// Silence is golden.\n",
            );
            foreach ( $guards as $name => $content ) {
                @file_put_contents( $dir . '/' . $name, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
            }
            update_option( self::DIR_OPTION, $dir, false );
            return $dir;
        }

        return '';
    }

    /**
     * Where a part folder may go, best first: the folder above WordPress (a
     * web server does not serve it on most hosts), then the content folder.
     *
     * @return string[]
     */
    private static function parent_candidates() {
        $candidates = array();
        $root       = realpath( ABSPATH );
        if ( false !== $root ) {
            $above = dirname( $root );
            if ( $above !== $root && self::may_write( $above ) ) {
                $candidates[] = $above;
            }
        }
        if ( self::may_write( WP_CONTENT_DIR ) ) {
            $candidates[] = rtrim( WP_CONTENT_DIR, '/' );
        }
        return $candidates;
    }

    /**
     * The first place a part folder could go, or ''.
     *
     * @return string
     */
    private static function writable_parent() {
        $stored = get_option( self::DIR_OPTION, '' );
        if ( is_string( $stored ) && '' !== $stored && is_dir( $stored ) ) {
            return $stored;
        }
        $candidates = self::parent_candidates();
        return empty( $candidates ) ? '' : $candidates[0];
    }

    /**
     * Whether PHP may write in a folder - open_basedir included, which
     * is_writable() alone reports as a PHP warning.
     *
     * @param string $dir
     * @return bool
     */
    private static function may_write( $dir ) {
        $base = ini_get( 'open_basedir' );
        if ( is_string( $base ) && '' !== $base ) {
            $inside = false;
            foreach ( explode( PATH_SEPARATOR, $base ) as $allowed ) {
                $allowed = rtrim( $allowed, '/' );
                if ( '' !== $allowed && ( $dir === $allowed || 0 === strpos( $dir . '/', $allowed . '/' ) ) ) {
                    $inside = true;
                    break;
                }
            }
            if ( ! $inside ) {
                return false;
            }
        }
        return @is_dir( $dir ) && @is_writable( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
    }
}
