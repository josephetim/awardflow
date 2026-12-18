<?php
/**
 * Helpers for tests that inspect rendered HTML.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Parses HTML and finds elements with XPath.
 */
trait HtmlAssertions {

	/**
	 * Parses an HTML fragment.
	 *
	 * @param string $html Markup.
	 */
	protected function dom( string $html ): DOMXPath {
		$document = new DOMDocument();
		libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="utf-8"?><body>' . $html . '</body>' );
		libxml_clear_errors();

		return new DOMXPath( $document );
	}

	/**
	 * Elements matching an XPath expression.
	 *
	 * @param DOMXPath $xpath      Parsed page.
	 * @param string   $expression XPath expression.
	 * @return list<DOMElement>
	 */
	protected function all( DOMXPath $xpath, string $expression ): array {
		$nodes = $xpath->query( $expression );
		$this->assertNotFalse( $nodes, $expression );

		$elements = array();
		foreach ( $nodes as $node ) {
			if ( $node instanceof DOMElement ) {
				$elements[] = $node;
			}
		}

		return $elements;
	}

	/**
	 * Checks that every visible form control has exactly one label.
	 *
	 * @param DOMXPath $xpath Parsed page.
	 */
	protected function assert_every_control_is_labelled( DOMXPath $xpath ): void {
		$controls = $this->all( $xpath, '//form//input[@type!="hidden" and @type!="submit"] | //form//select | //form//textarea' );
		$this->assertNotSame( array(), $controls );

		foreach ( $controls as $control ) {
			$id = $control->getAttribute( 'id' );
			$this->assertNotSame( '', $id, 'Control without an id: ' . $control->getAttribute( 'name' ) );
			$this->assertCount( 1, $this->all( $xpath, "//label[@for='{$id}']" ), "Label for {$id}" );
		}
	}
}
