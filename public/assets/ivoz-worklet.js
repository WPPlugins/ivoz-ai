/**
 * ivoz-capture — AudioWorkletProcessor
 * Downsamples the mic (context sample rate, mono) to 16 kHz linear-16 PCM and
 * posts it to the main thread in 20 ms frames (320 samples) as Int16Array.
 */
class IvozCaptureProcessor extends AudioWorkletProcessor {
	constructor() {
		super();
		this._ratio = sampleRate / 16000; // `sampleRate` is global in worklet scope
		this._carry = new Float32Array( 0 );
		this._out = [];
		this._muted = false;

		// Absolute position tracking, in exact integers — NOT a fractional
		// position accumulated by repeated `+= this._ratio` across every
		// process() call. That accumulates floating-point rounding error
		// (this._ratio is rarely exactly representable, e.g. 44100/16000 =
		// 2.75625) over potentially hundreds of thousands of additions in a
		// long call, producing measurable pitch/timing drift over time. Each
		// output sample's source position is instead computed fresh as
		// `outCount * ratio`, a single multiply with bounded (non-
		// accumulating) error, relative to how many *input* samples have
		// already been permanently consumed — both exact integer counters.
		this._outCount = 0;
		this._inConsumedTotal = 0;

		this.port.onmessage = ( e ) => {
			if ( e.data && e.data.type === 'mute' ) {
				this._muted = !! e.data.value;
			}
		};
	}

	process( inputs ) {
		const ch = inputs[ 0 ] && inputs[ 0 ][ 0 ];
		if ( ! ch || ch.length === 0 ) {
			return true;
		}

		let buf;
		if ( this._carry.length ) {
			buf = new Float32Array( this._carry.length + ch.length );
			buf.set( this._carry, 0 );
			buf.set( ch, this._carry.length );
		} else {
			buf = ch;
		}

		let posInBuf = this._outCount * this._ratio - this._inConsumedTotal;
		while ( posInBuf + 1 < buf.length ) {
			const idx = Math.floor( posInBuf );
			const frac = posInBuf - idx;
			let s = buf[ idx ] * ( 1 - frac ) + buf[ idx + 1 ] * frac;
			if ( s > 1 ) {
				s = 1;
			} else if ( s < -1 ) {
				s = -1;
			}
			this._out.push( s < 0 ? ( s * 0x8000 ) | 0 : ( s * 0x7fff ) | 0 );

			if ( this._out.length === 320 ) {
				if ( ! this._muted ) {
					const pcm = Int16Array.from( this._out );
					this.port.postMessage( pcm, [ pcm.buffer ] );
				}
				this._out.length = 0;
			}

			this._outCount++;
			posInBuf = this._outCount * this._ratio - this._inConsumedTotal;
		}

		// posInBuf here is the position of the NEXT (not-yet-produced) output
		// sample, which the loop above deliberately runs past the end of buf
		// to detect — but that overshoot must never be reported as "consumed".
		// Capping it to buf.length was missing before, so _inConsumedTotal
		// (an exact integer meant to equal the real number of input samples
		// ever consumed) silently absorbed that overshoot every call — for a
		// 128-frame render quantum this is essentially always non-zero, so it
		// accumulated across the whole capture and produced real drift (e.g.
		// 161,250 output samples instead of 160,000 for 10s @ 48kHz -> 16kHz),
		// even though the ratio itself (48000/16000 = 3) has zero float error.
		const consumed = Math.min( buf.length, Math.floor( posInBuf ) );
		this._carry = buf.slice( consumed );
		this._inConsumedTotal += consumed;

		return true;
	}
}

registerProcessor( 'ivoz-capture', IvozCaptureProcessor );
