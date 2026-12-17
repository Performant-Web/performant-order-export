<?php
/**
 * A minimal WP-CLI test double: PHPUnit loads it when WP-CLI is not there, and PHPStan scans it.
 * It records success and error messages, and error() throws as the real one exits.
 *
 * @package Performant\OrderExport
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile, Universal.Namespaces.DisallowCurlyBraceSyntax, Universal.Namespaces.OneDeclarationPerFile, WordPress.NamingConventions.PrefixAllGlobals, Generic.Classes.OpeningBraceSameLine

namespace {

	/**
	 * Thrown by the double's WP_CLI::error().
	 */
	class WP_CLI_Test_Error extends RuntimeException {
	}

	/**
	 * The calls the plugin makes, recorded.
	 */
	class WP_CLI {

		/**
		 * Commands added: name => callable.
		 *
		 * @var array<string, mixed>
		 */
		public static array $commands = array();

		/**
		 * Success messages.
		 *
		 * @var list<string>
		 */
		public static array $successes = array();

		/**
		 * Error messages.
		 *
		 * @var list<string>
		 */
		public static array $errors = array();

		/**
		 * Forget what was recorded.
		 */
		public static function reset(): void {
			self::$successes = array();
			self::$errors    = array();
		}

		/**
		 * Record a command.
		 *
		 * @param string $name     The command.
		 * @param mixed  $callable What runs it.
		 */
		public static function add_command( string $name, $callable ): bool {
			self::$commands[ $name ] = $callable;
			return true;
		}

		/**
		 * Record a success.
		 *
		 * @param string $message The message.
		 */
		public static function success( string $message ): void {
			self::$successes[] = $message;
		}

		/**
		 * Record an error and stop, as the real one exits.
		 *
		 * @param string $message The message.
		 * @return never
		 * @throws WP_CLI_Test_Error Always.
		 */
		public static function error( string $message ) {
			self::$errors[] = $message;
			throw new WP_CLI_Test_Error( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test double.
		}
	}
}

namespace WP_CLI\Utils {

	/**
	 * A progress bar that draws nothing.
	 *
	 * @param string $message The label.
	 * @param int    $count   The total.
	 */
	function make_progress_bar( string $message, int $count ): \WP_CLI_Test_Progress {
		unset( $message, $count );
		return new \WP_CLI_Test_Progress();
	}
}

namespace {

	/**
	 * The double's progress bar.
	 */
	class WP_CLI_Test_Progress {

		/**
		 * One step.
		 */
		public function tick(): void {
		}

		/**
		 * Done.
		 */
		public function finish(): void {
		}
	}
}
