<?php
/** Pure protocol rules, shared by both ends and isolated tests. */
namespace SeedPeddler\Bridge;

function signature( string $body, string $timestamp, string $nonce, string $secret ): string {
	return hash_hmac( 'sha256', "spcb-v1\n$timestamp\n$nonce\n" . hash( 'sha256', $body ), $secret );
}
function valid_signature( string $body, string $timestamp, string $nonce, string $provided, string $secret, int $now ): bool {
	return strlen( $secret ) >= 32 && ctype_digit( $timestamp ) && abs( $now - (int) $timestamp ) <= 300
		&& preg_match( '/^[a-f0-9]{32}$/D', $nonce ) && preg_match( '/^[a-f0-9]{64}$/D', $provided )
		&& hash_equals( signature( $body, $timestamp, $nonce, $secret ), $provided );
}
function normalize_lines( array $lines ): array {
	if ( ! $lines || count( $lines ) > 100 ) { throw new \InvalidArgumentException( 'Invalid line count.' ); }
	$out = array();
	foreach ( $lines as $line ) {
		$id = filter_var( $line['id'] ?? null, FILTER_VALIDATE_INT );
		$qty = filter_var( $line['quantity'] ?? null, FILTER_VALIDATE_INT );
		if ( ! $id || $id < 1 || ! $qty || $qty < 1 || $qty > 10000 ) { throw new \InvalidArgumentException( 'Invalid product or quantity.' ); }
		$out[ $id ] = ( $out[ $id ] ?? 0 ) + $qty;
		if ( $out[ $id ] > 10000 ) { throw new \InvalidArgumentException( 'Quantity is too large.' ); }
	}
	ksort( $out, SORT_NUMERIC );
	return $out;
}
function fingerprint( array $lines ): string { return hash( 'sha256', json_encode( normalize_lines( $lines ) ) ); }
function sellable_quantity( $quantity, int $held, int $buffer, bool $in_stock, bool $backorders ): int {
	if ( ! is_numeric( $quantity ) || ! $in_stock ) { return 0; }
	return max( 0, (int) floor( (float) $quantity ) - max( 0, $held ) - max( 0, $buffer ) );
}
/** Older peers omit these fields and remain finite-stock only. */
function imported_stock( array $row ): array {
	$mode = in_array( $row['backorders'] ?? 'no', array( 'yes', 'notify' ), true ) ? 'notify' : 'no';
	$status = $row['stock_status'] ?? null;
	if ( 'outofstock' === $status ) { $mode = 'no'; }
	$quantity = max( 0, (int) $row['quantity'] );
	if ( in_array( $status, array( 'outofstock', 'onbackorder' ), true ) ) { $quantity = 0; }
	return array( 'quantity' => $quantity, 'backorders' => $mode, 'status' => $quantity > 0 ? 'instock' : ( 'no' !== $mode ? 'onbackorder' : 'outofstock' ) );
}
function fresh( int $seen, int $now, int $minutes ): bool { return $seen > 0 && $seen <= $now + 60 && $now - $seen <= $minutes * 60; }
