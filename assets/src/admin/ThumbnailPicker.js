/**
 * Reusable WordPress Media Library circular thumbnail picker for doctors and services.
 */
import './catalog.css';
import { createElement, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export const ThumbnailPicker = ( {
	label,
	thumbnailId = null,
	thumbnailUrl = null,
	disabled = false,
	onChange,
} ) => {
	const frameRef = useRef( null );
	const [ failedUrl, setFailedUrl ] = useState( '' );
	const [ unavailableNotice, setUnavailableNotice ] = useState( '' );

	const showImage = Boolean( thumbnailUrl && failedUrl !== thumbnailUrl );

	const openMediaFrame = () => {
		setUnavailableNotice( '' );

		if ( typeof window === 'undefined' || ! window.wp?.media ) {
			setUnavailableNotice(
				__(
					'WordPress Media Library is unavailable on this screen.',
					'mahan-clinic-booking'
				)
			);
			return;
		}

		if ( ! frameRef.current ) {
			frameRef.current = window.wp.media( {
				title: __( 'Select image thumbnail', 'mahan-clinic-booking' ),
				library: { type: 'image' },
				multiple: false,
				button: {
					text: __( 'Use image', 'mahan-clinic-booking' ),
				},
			} );

			frameRef.current.on( 'select', () => {
				const selection = frameRef.current
					.state()
					.get( 'selection' )
					.first();
				const attachment = selection ? selection.toJSON() : null;
				if ( ! attachment || ! attachment.id ) {
					return;
				}
				const resolvedUrl =
					attachment.sizes?.thumbnail?.url || attachment.url || '';
				setFailedUrl( '' );
				onChange?.( {
					thumbnail_id: Number( attachment.id ),
					thumbnail_url: resolvedUrl || null,
				} );
			} );
		}

		frameRef.current.open();
	};

	const removeImage = () => {
		setFailedUrl( '' );
		setUnavailableNotice( '' );
		onChange?.( {
			thumbnail_id: null,
			thumbnail_url: null,
		} );
	};

	return createElement(
		'div',
		{ className: 'mc-thumbnail-picker-wrapper' },
		label &&
			createElement(
				'span',
				{ className: 'mc-thumbnail-picker-label' },
				label
			),
		createElement(
			'div',
			{ className: 'mc-thumbnail-picker' },
			showImage
				? createElement( 'img', {
						className: 'mc-thumbnail-preview',
						src: thumbnailUrl,
						alt: '',
						onError: () => setFailedUrl( thumbnailUrl ),
				  } )
				: createElement( 'span', {
						className: 'mc-thumbnail-preview-placeholder',
						'aria-hidden': 'true',
				  } ),
			createElement(
				'div',
				{ className: 'mc-thumbnail-picker-controls' },
				createElement(
					'button',
					{
						type: 'button',
						className: 'button',
						disabled,
						onClick: openMediaFrame,
					},
					thumbnailId
						? __( 'Change image', 'mahan-clinic-booking' )
						: __( 'Select image', 'mahan-clinic-booking' )
				),
				thumbnailId
					? createElement(
							'button',
							{
								type: 'button',
								className: 'button',
								disabled,
								onClick: removeImage,
							},
							__( 'Remove image', 'mahan-clinic-booking' )
					  )
					: null
			)
		),
		unavailableNotice
			? createElement(
					'p',
					{ className: 'description', role: 'status' },
					unavailableNotice
			  )
			: null
	);
};

export const CatalogTableThumbnail = ( { thumbnailUrl = null } ) => {
	const [ failedUrl, setFailedUrl ] = useState( '' );
	const showImage = Boolean( thumbnailUrl && failedUrl !== thumbnailUrl );

	return showImage
		? createElement( 'img', {
				className: 'mc-catalog-table-thumb',
				src: thumbnailUrl,
				alt: '',
				loading: 'lazy',
				onError: () => setFailedUrl( thumbnailUrl ),
		  } )
		: createElement( 'span', {
				className: 'mc-catalog-table-thumb-placeholder',
				'aria-hidden': 'true',
		  } );
};
