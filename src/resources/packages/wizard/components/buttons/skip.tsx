import React from 'react';
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { Button } from '@wordpress/components';
import { useSelect, useDispatch } from '@wordpress/data';
import { useEffect, useState } from '@wordpress/element';
import { MODAL_STORE_KEY, SETTINGS_STORE_KEY } from '../../data';
import { API_ENDPOINT } from '../../data/settings/constants';

const SkipButton = ( { skipToNextTab, tabIndex, isLastTab, buttonText = __( 'Skip step', 'event-tickets' ) } ) => {
	const skipTab = useDispatch( SETTINGS_STORE_KEY ).skipTab;
	const closeModal = useDispatch( MODAL_STORE_KEY ).closeModal;

	const getSettings = useSelect( ( select ) => select( SETTINGS_STORE_KEY ).getSettings );
	const getCompletedTabs = useSelect( ( select ) => select( SETTINGS_STORE_KEY ).getCompletedTabs );
	const getSkippedTabs = useSelect( ( select ) => select( SETTINGS_STORE_KEY ).getSkippedTabs );

	const [ isClicked, setClicked ] = useState( false );

	useEffect( () => {
		const handleSkipWizard = async () => {
			// Mark tab as skipped.
			skipTab( tabIndex );

			// A copy: getSettings() returns the store's own state.
			const settings = { ...getSettings(), ...( isLastTab && { finished: true } ) };

			const result = await apiFetch( {
				method: 'POST',
				data: {
					...settings, // Add settings data
					completedTabs: getCompletedTabs(), // Include completedTabs
					skippedTabs: getSkippedTabs(), // Include skippedTabs
				},
				path: API_ENDPOINT,
			} );

			if ( result.success ) {
				if ( ! isLastTab ) {
					skipToNextTab();
				} else {
					setTimeout( () => {
						closeModal();
					}, 1000 );
				}
			} else {
				// Handle error - close modal.
				setTimeout( () => {
					closeModal();
				}, 1000 );
			}
		};

		if ( isClicked ) {
			handleSkipWizard();
		}
	}, [ isClicked ] );

	return (
		<Button
			variant="link"
			onClick={ () => setClicked( true ) }
			className="tec-tickets-onboarding__button tec-tickets-onboarding__button--skip"
		>
			{ buttonText }
		</Button>
	);
};

export default SkipButton;
