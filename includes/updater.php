<?php
/**
 * One-click GitHub updater, modelled on the Henley Fan Fulfillment Hub plugin.
 */
defined( 'ABSPATH' ) || exit;

const HFC_FO_REPO = 'Xeroom/HFC-Fast-WC-Orders';
const HFC_FO_FILE = 'hfc-fast-wc-orders.php';

add_action( 'admin_post_hfc_fast_order_update', 'hfc_fo_handle_update' );

function hfc_fo_installed_version() {
	$data = get_file_data( dirname( __DIR__ ) . '/' . HFC_FO_FILE, array( 'Version' => 'Version' ) );
	return ! empty( $data['Version'] ) ? $data['Version'] : '0';
}

function hfc_fo_github_token() {
	$options = array(
		get_option( 'git_updater_github_token', '' ),
		get_option( 'git_updater_github_access_token', '' ),
		get_option( 'github_access_token', '' ),
	);
	foreach ( $options as $option ) {
		if ( is_string( $option ) && '' !== trim( $option ) ) {
			return trim( $option );
		}
	}
	return '';
}

function hfc_fo_remove_path( $path ) {
	if ( is_file( $path ) || is_link( $path ) ) {
		return unlink( $path );
	}
	if ( ! is_dir( $path ) ) {
		return true;
	}
	$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $iterator as $entry ) {
		$removed = ! $entry->isLink() && $entry->isDir() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() );
		if ( ! $removed ) {
			return false;
		}
	}
	return rmdir( $path );
}

function hfc_fo_headers( $accept ) {
	$headers = array( 'User-Agent' => 'WordPress', 'Accept' => $accept );
	$token   = hfc_fo_github_token();
	if ( '' !== $token ) {
		$headers['Authorization'] = 'Bearer ' . $token;
	}
	return $headers;
}

/** Returns the latest version on the main branch, or a string error prefixed with "error:". */
function hfc_fo_remote_version() {
	$res = wp_remote_get( 'https://api.github.com/repos/' . HFC_FO_REPO . '/contents/' . HFC_FO_FILE . '?ref=main&t=' . time(), array( 'timeout' => 30, 'headers' => hfc_fo_headers( 'application/vnd.github.raw+json' ) ) );
	if ( is_wp_error( $res ) ) {
		return 'error:Could not check the latest version: ' . $res->get_error_message();
	}
	$code = wp_remote_retrieve_response_code( $res );
	if ( 200 !== $code ) {
		return 'error:Could not check the latest version (HTTP ' . $code . ').';
	}
	if ( ! preg_match( '/^\s*\*\s*Version:\s*([^\r\n]+)/m', wp_remote_retrieve_body( $res ), $m ) ) {
		return 'error:The latest version could not be read from GitHub.';
	}
	return trim( $m[1] );
}

function hfc_fo_install_update( $remote_ver ) {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	$temp_file = wp_tempnam( 'hfc-fo-update' );
	$temp_zip  = $temp_file ? $temp_file . '.zip' : '';
	$temp_dir  = trailingslashit( get_temp_dir() ) . 'hfc-fo-update-' . wp_generate_uuid4();
	$error     = '';
	if ( ! $temp_file || ! rename( $temp_file, $temp_zip ) || ! wp_mkdir_p( $temp_dir ) ) {
		$error = 'Could not prepare temporary storage.';
	} else {
		$download = wp_remote_get( 'https://api.github.com/repos/' . HFC_FO_REPO . '/zipball/main', array( 'timeout' => 120, 'stream' => true, 'filename' => $temp_zip, 'headers' => hfc_fo_headers( 'application/vnd.github+json' ) ) );
		if ( is_wp_error( $download ) ) {
			$error = $download->get_error_message();
		} elseif ( 200 !== wp_remote_retrieve_response_code( $download ) ) {
			$error = 'GitHub returned HTTP ' . wp_remote_retrieve_response_code( $download ) . ' while downloading the update.';
		} else {
			global $wp_filesystem;
			if ( ! WP_Filesystem() ) {
				$error = 'Could not initialize the WordPress filesystem.';
			} else {
				$unzipped = unzip_file( $temp_zip, $temp_dir );
				if ( is_wp_error( $unzipped ) ) {
					$error = implode( ' ', $unzipped->get_error_messages() );
				} else {
					$source = '';
					foreach ( glob( $temp_dir . '/*', GLOB_ONLYDIR ) as $dir ) {
						if ( file_exists( $dir . '/' . HFC_FO_FILE ) ) {
							$source = trailingslashit( $dir );
							break;
						}
					}
					$data = $source ? get_file_data( $source . HFC_FO_FILE, array( 'Version' => 'Version' ) ) : array();
					if ( ! $source ) {
						$error = 'The downloaded archive did not contain the plugin file.';
					} elseif ( empty( $data['Version'] ) || version_compare( $data['Version'], $remote_ver, '!=' ) ) {
						$error = 'The downloaded archive does not match the version reported by GitHub.';
					} else {
						$copied = copy_dir( $source, dirname( __DIR__ ) );
						if ( is_wp_error( $copied ) ) {
							$error = implode( ' ', $copied->get_error_messages() );
						}
					}
				}
			}
		}
	}
	if ( $temp_dir ) {
		hfc_fo_remove_path( $temp_dir );
	}
	if ( $temp_zip ) {
		hfc_fo_remove_path( $temp_zip );
	}
	return $error;
}

function hfc_fo_handle_update() {
	if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'update_plugins' ) ) {
		wp_die( 'Unauthorized.', '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'hfc_fast_order_update' );
	$current = hfc_fo_installed_version();
	$type    = 'error';
	try {
		$remote = hfc_fo_remote_version();
		if ( 0 === strpos( $remote, 'error:' ) ) {
			$message = substr( $remote, 6 );
		} elseif ( ! version_compare( $remote, $current, '>' ) ) {
			$type    = 'success';
			$message = 'Already running the latest version (v' . $current . ').';
		} else {
			$error = hfc_fo_install_update( $remote );
			if ( '' === $error ) {
				wp_clean_plugins_cache( true );
				delete_site_transient( 'update_plugins' );
				$type    = 'success';
				$message = 'Updated from v' . $current . ' to v' . $remote . '.';
			} else {
				$message = 'The update could not be installed: ' . $error;
			}
		}
	} catch ( Throwable $e ) {
		$message = 'The update failed: ' . $e->getMessage();
	}
	set_transient( 'hfc_fo_update_notice_' . get_current_user_id(), array( 'type' => $type, 'message' => $message ), MINUTE_IN_SECONDS );
	wp_safe_redirect( admin_url( 'admin.php?page=hfc-fast-order' ) );
	exit;
}

function hfc_fo_render_update_ui() {
	$key    = 'hfc_fo_update_notice_' . get_current_user_id();
	$notice = get_transient( $key );
	if ( is_array( $notice ) && isset( $notice['type'], $notice['message'] ) ) {
		delete_transient( $key );
		$class = 'success' === $notice['type'] ? 'notice-success' : 'notice-error';
		echo '<div class="notice ' . esc_attr( $class ) . '"><p>' . esc_html( $notice['message'] ) . '</p></div>';
	}
	if ( current_user_can( 'update_plugins' ) ) {
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=hfc_fast_order_update' ), 'hfc_fast_order_update' );
		echo '<p><a href="' . esc_url( $url ) . '" class="button">🔄 Check &amp; Install Update (v' . esc_html( hfc_fo_installed_version() ) . ')</a></p>';
	}
}
