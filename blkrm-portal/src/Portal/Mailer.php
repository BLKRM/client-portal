<?php
/**
 * Branded portal emails: a black BLKRM header, a short message, one button.
 * Sent as HTML with a plain-text fallback line under the button.
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Portal;

defined( 'ABSPATH' ) || exit;

/**
 * Mailer.
 */
final class Mailer {

	/**
	 * Send one branded email.
	 *
	 * @param string   $to      Recipient.
	 * @param string   $subject Subject (no site prefix added).
	 * @param array    $args    {heading, lines[], button, url, after[]}.
	 * @return bool Whether wp_mail accepted it.
	 */
	public static function send( $to, $subject, array $args ) {
		if ( ! is_email( $to ) ) {
			return false;
		}
		$html    = self::render( $subject, $args );
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		return (bool) wp_mail( $to, $subject, $html, $headers );
	}

	/**
	 * Build the HTML body. Inline styles only (email clients ignore <style>).
	 *
	 * @param string $subject Subject, used as the preheader.
	 * @param array  $args    See send().
	 * @return string
	 */
	public static function render( $subject, array $args ) {
		$args = wp_parse_args(
			$args,
			array(
				'heading' => '',
				'lines'   => array(),
				'button'  => '',
				'url'     => '',
				'after'   => array(),
			)
		);
		$font = "font-family:'Proxima Nova',Helvetica,Arial,sans-serif;";
		$p    = 'margin:0 0 16px;font-size:16px;line-height:1.5;color:#141416;' . $font;
		$out  = '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>';
		$out .= '<body style="margin:0;padding:0;background:#F6F6F4;">';
		$out .= '<div style="display:none;max-height:0;overflow:hidden;">' . esc_html( $subject ) . '</div>';
		$out .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#F6F6F4;"><tr><td align="center" style="padding:32px 16px;">';
		$out .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#FFFFFF;">';
		$out .= '<tr><td style="background:#0F0F10;padding:22px 32px;color:#FFFFFF;font-size:20px;font-weight:800;letter-spacing:.04em;' . $font . '">BLKRM<span style="color:#FDC651;">.</span> <span style="font-size:11px;font-weight:600;letter-spacing:.2em;color:rgba(255,255,255,.72);">CLIENT PORTAL</span></td></tr>';
		$out .= '<tr><td style="padding:32px;">';
		if ( '' !== $args['heading'] ) {
			$out .= '<h1 style="margin:0 0 20px;font-size:26px;line-height:1.1;font-weight:800;text-transform:uppercase;color:#141416;' . $font . '">' . esc_html( $args['heading'] ) . '<span style="color:#FDC651;">.</span></h1>';
		}
		foreach ( (array) $args['lines'] as $line ) {
			$out .= '<p style="' . $p . '">' . esc_html( $line ) . '</p>';
		}
		if ( '' !== $args['button'] && '' !== $args['url'] ) {
			$out .= '<p style="margin:28px 0;"><a href="' . esc_url( $args['url'] ) . '" style="display:inline-block;padding:14px 28px;background:#FDC651;color:#141416;border-radius:999px;font-size:13px;font-weight:700;letter-spacing:.16em;text-transform:uppercase;text-decoration:none;' . $font . '">' . esc_html( $args['button'] ) . '</a></p>';
			$out .= '<p style="margin:0 0 16px;font-size:13px;line-height:1.5;color:#6B6B70;' . $font . '">' . esc_html__( 'If the button doesn’t work, copy this link into your browser:', 'blkrm-portal' ) . '<br><a href="' . esc_url( $args['url'] ) . '" style="color:#141416;word-break:break-all;">' . esc_html( $args['url'] ) . '</a></p>';
		}
		foreach ( (array) $args['after'] as $line ) {
			$out .= '<p style="margin:0 0 12px;font-size:13px;line-height:1.5;color:#6B6B70;' . $font . '">' . esc_html( $line ) . '</p>';
		}
		$out .= '</td></tr></table>';
		$out .= '<p style="margin:16px 0 0;font-size:12px;color:#6B6B70;' . $font . '">' . esc_html__( 'Questions? Write to help@blkrm.com', 'blkrm-portal' ) . '</p>';
		$out .= '</td></tr></table></body></html>';
		return $out;
	}
}
