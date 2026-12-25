import {
	validateDoctorForm,
	validateLocalizedMap,
	validateServiceForm,
} from '../../assets/src/admin/catalog-validation';

const DOC_1 = '11111111-1111-4111-8111-111111111111';
const DOC_2 = '22222222-2222-4222-8222-222222222222';

describe( 'IMP-033 catalog validation helpers', () => {
	test( 'rejects missing, empty, control-char, or oversized localized names without fallback', () => {
		const missingAr = validateLocalizedMap(
			{ fa: 'دکتر الف', ar: '   ', en: 'Dr. A' },
			'Doctor name'
		);
		expect( missingAr.valid ).toBe( false );
		expect( missingAr.errors.ar ).toMatch( /AR/ );

		const controlChar = validateLocalizedMap(
			{ fa: 'دکتر\nالف', ar: 'د. أ', en: 'Dr. A' },
			'Doctor name'
		);
		expect( controlChar.valid ).toBe( false );
		expect( controlChar.errors.fa ).toMatch( /control/i );

		const tooLong = validateLocalizedMap(
			{ fa: 'آ'.repeat( 192 ), ar: 'أ', en: 'A' },
			'Doctor name'
		);
		expect( tooLong.valid ).toBe( false );
		expect( tooLong.errors.fa ).toMatch( /191/ );
	} );

	test( 'validates doctor form strictly', () => {
		const invalid = validateDoctorForm( {
			names: { fa: 'دکتر', ar: '', en: 'Doctor' },
			is_active: 'true',
		} );
		expect( invalid.valid ).toBe( false );
		expect( invalid.errors.length ).toBeGreaterThanOrEqual( 2 );

		const valid = validateDoctorForm( {
			names: { fa: ' دکتر الف ', ar: ' د. أ ', en: ' Dr. A ' },
			is_active: true,
		} );
		expect( valid.valid ).toBe( true );
		expect( valid.payload ).toEqual( {
			names: { fa: 'دکتر الف', ar: 'د. أ', en: 'Dr. A' },
			is_active: true,
			thumbnail_id: null,
		} );

		const withThumb = validateDoctorForm( {
			names: { fa: 'دکتر الف', ar: 'د. أ', en: 'Dr. A' },
			is_active: true,
			thumbnail_id: 42,
		} );
		expect( withThumb.valid ).toBe( true );
		expect( withThumb.payload.thumbnail_id ).toBe( 42 );

		const badThumb = validateDoctorForm( {
			names: { fa: 'دکتر الف', ar: 'د. أ', en: 'Dr. A' },
			is_active: true,
			thumbnail_id: 0,
		} );
		expect( badThumb.valid ).toBe( false );
	} );

	test( 'rejects invalid age bounds, invalid extra keys, unmapped public extras, and empty/duplicate assignments', () => {
		const doctors = [ { doctor_id: DOC_1 }, { doctor_id: DOC_2 } ];
		const mappedExtras = [
			{
				local_key: 'company_name',
				didar_title: 'Company',
				is_compatible: true,
				status: 'ready',
			},
			{
				local_key: 'legacy_num',
				didar_title: 'Legacy Num',
				is_compatible: false,
				status: 'incompatible',
			},
		];

		// Age inversion & decimal age.
		const badAge = validateServiceForm(
			{
				names: { fa: 'دندان', ar: 'أسنان', en: 'Dental' },
				is_active: true,
				gender_rule: 'any',
				min_age: '40',
				max_age: '20',
				extras: [],
				assigned_doctor_ids: [ DOC_1 ],
			},
			doctors,
			mappedExtras
		);
		expect( badAge.valid ).toBe( false );
		expect( badAge.errors ).toContain(
			'Minimum age cannot exceed maximum age.'
		);

		const decimalAge = validateServiceForm(
			{
				names: { fa: 'دندان', ar: 'أسنان', en: 'Dental' },
				is_active: true,
				gender_rule: 'any',
				min_age: '12.5',
				max_age: '',
				extras: [],
				assigned_doctor_ids: [ DOC_1 ],
			},
			doctors,
			mappedExtras
		);
		expect( decimalAge.valid ).toBe( false );

		// Reserved key, duplicate key, and unmapped/incompatible public extra.
		const badExtras = validateServiceForm(
			{
				names: { fa: 'دندان', ar: 'أسنان', en: 'Dental' },
				is_active: true,
				gender_rule: 'female',
				min_age: '',
				max_age: '',
				extras: [
					{
						key: 'first_name',
						type: 'text',
						labels: { fa: 'نام', ar: 'الاسم', en: 'First' },
						required: false,
						is_public: false,
					},
					{
						key: 'legacy_num',
						type: 'text',
						labels: { fa: 'کد', ar: 'رمز', en: 'Code' },
						required: true,
						is_public: true,
					},
					{
						key: 'legacy_num',
						type: 'text',
						labels: { fa: 'کد ۲', ar: 'رمز ٢', en: 'Code 2' },
						required: false,
						is_public: false,
					},
				],
				assigned_doctor_ids: [ DOC_1 ],
			},
			doctors,
			mappedExtras
		);
		expect( badExtras.valid ).toBe( false );
		expect(
			badExtras.errors.some( ( msg ) => /reserved/i.test( msg ) )
		).toBe( true );
		expect(
			badExtras.errors.some( ( msg ) => /duplicates/i.test( msg ) )
		).toBe( true );
		expect(
			badExtras.errors.some( ( msg ) =>
				/cannot be marked public/i.test( msg )
			)
		).toBe( true );

		// Zero assigned doctors or unknown doctor ID.
		const noDoctors = validateServiceForm(
			{
				names: { fa: 'دندان', ar: 'أسنان', en: 'Dental' },
				is_active: true,
				gender_rule: 'any',
				min_age: '',
				max_age: '',
				extras: [],
				assigned_doctor_ids: [],
			},
			doctors,
			mappedExtras
		);
		expect( noDoctors.valid ).toBe( false );
		expect( noDoctors.errors ).toContain(
			'Each service requires at least one assigned doctor.'
		);

		// Valid service with mapped public extra and assigned doctors.
		const validService = validateServiceForm(
			{
				names: { fa: 'جراحی', ar: 'جراحة', en: 'Surgery' },
				is_active: true,
				gender_rule: 'male',
				min_age: '18',
				max_age: '65',
				extras: [
					{
						key: 'company_name',
						type: 'text',
						labels: { fa: 'شرکت', ar: 'الشركة', en: 'Company' },
						required: true,
						is_public: true,
					},
				],
				assigned_doctor_ids: [ DOC_1, DOC_2 ],
			},
			doctors,
			mappedExtras
		);
		expect( validService.valid ).toBe( true );
		expect( validService.servicePayload.min_age ).toBe( 18 );
		expect( validService.servicePayload.max_age ).toBe( 65 );
		expect( validService.assignedDoctorIds ).toEqual( [ DOC_1, DOC_2 ] );
	} );
} );
