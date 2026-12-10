<?php
/**
 * Plain-language content from the City of West Kelowna Official Community Plan Bylaw No. 0300
 * (consolidated version). Page numbers are the printed OCP page numbers.
 *
 * Sources inside the bylaw:
 *  - Designations: Section 2.2, Table 4 "General Land Use Summary Table" (pages 24 to 27)
 *    and the designation sections 2.3 to 2.19.
 *  - Development permit areas: Section 4 (pages 112 to 185).
 *  - Targets: Section 1.5 (pages 7 to 15) and Section 1.6 (page 16).
 *
 * Update this file if the City amends the OCP.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(

	'bylaw' => array(
		'name'      => 'Official Community Plan Bylaw No. 0300 (consolidated)',
		'page_url'  => 'https://www.westkelownacity.ca/city-hall/bylaws/official-community-plan/',
		'full_pdf'  => 'https://www.westkelownacity.ca/media/wbvk4i2p/ocp-bylaw-no-300-consolidated.pdf',
		'sections'  => array(
			1 => array( 'title' => 'Introduction and Community Vision', 'url' => 'https://www.westkelownacity.ca/media/jo2aw42d/0300-official-community-plan-section-1.pdf' ),
			2 => array( 'title' => 'Land Use Designations', 'url' => 'https://www.westkelownacity.ca/media/2zqf0c02/0300-official-community-plan-section-2.pdf' ),
			3 => array( 'title' => 'Policies', 'url' => 'https://www.westkelownacity.ca/media/eazihxpj/0300-official-community-plan-section-3.pdf' ),
			4 => array( 'title' => 'Development Permit Areas and Guidelines', 'url' => 'https://www.westkelownacity.ca/media/dqmfdici/0300-official-community-plan-section-4.pdf' ),
			5 => array( 'title' => 'Implementation', 'url' => 'https://www.westkelownacity.ca/media/mysnt2k5/0300-official-community-plan-section-5.pdf' ),
		),
		'height_note'  => 'Low-rise is 1 to 3 storeys, mid-rise 4 to 6 and high-rise 7 to 19. The OCP says maximum heights are only reachable through density bonusing in the Zoning Bylaw.',
	),

	/* Designations, keyed by the GIS code. "section" and "page" point to the full description. */
	'designations' => array(
		'WUC-MUC' => array(
			'title'   => 'Westbank Urban Centre: Mixed-Use Corridor (Area A)',
			'purpose' => 'A high-density downtown core mixing homes, shops and offices, with open space and public amenities built in.',
			'uses'    => array( 'Mixed-use buildings', 'Institutional uses and related housing', 'Live-work units' ),
			'height'  => 'High-rise, up to 19 storeys',
			'section' => '2.3', 'page' => 28,
		),
		'WUC-CC' => array(
			'title'   => 'Westbank Urban Centre: Commercial Core (Area B)',
			'purpose' => 'A high-density district focused on commerce and offices, with some mixed-use housing and public and private amenities.',
			'uses'    => array( 'Commercial, including office and retail', 'Mixed-use buildings', 'Institutional uses and related housing', 'Live-work units' ),
			'height'  => 'Mid-rise to high-rise, up to 15 storeys',
			'section' => '2.4', 'page' => 30,
		),
		'WUC-RS' => array(
			'title'   => 'Westbank Urban Centre: Residential Shoulders (Area C)',
			'purpose' => 'A medium-density residential area that steps down from downtown Westbank to the surrounding neighbourhoods, with some shops, services and community uses.',
			'uses'    => array( 'Multi-unit housing', 'Mixed-use buildings (commercial and institutional at ground or podium level, up to 4 storeys)', 'Townhouses at ground or podium level', 'Housing related to institutional uses', 'Live-work units' ),
			'height'  => 'Mid-rise to high-rise, up to 12 storeys, with low-rise at the edges',
			'section' => '2.5', 'page' => 32,
		),
		'BUC' => array(
			'title'   => 'Boucherie Urban Centre',
			'purpose' => 'A second urban centre mixing homes, shops and offices, with generous open space and public amenities.',
			'uses'    => array( 'Mixed-use buildings', 'Commercial, including office and retail', 'Multi-unit housing', 'Townhouses', 'Institutional uses and related housing', 'Live-work units' ),
			'height'  => 'Mid-rise to high-rise, up to 12 storeys',
			'section' => '2.6', 'page' => 34,
		),
		'NC' => array(
			'title'   => 'Neighbourhood Centre',
			'purpose' => 'Smaller centres within neighbourhoods, with a mix of housing types, shops and services, some offices and open space.',
			'uses'    => array( 'Small-scale commercial', 'Institutional uses and related housing', 'Mixed-use buildings', 'Multi-unit housing', 'Townhouses', 'Ground-level live-work units' ),
			'height'  => 'Low-rise to mid-rise, up to 6 storeys',
			'section' => '2.7', 'page' => 36,
		),
		'MDR' => array(
			'title'   => 'Medium Density Residential',
			'purpose' => 'Low-rise housing such as townhouses up to 3 storeys and multi-unit buildings (more than three units) up to 4 storeys.',
			'uses'    => array( 'Townhouses', 'Duplexes', 'Multi-unit housing' ),
			'height'  => 'Townhouses and duplexes up to 3 storeys; multi-unit housing up to 4 storeys',
			'section' => '2.8', 'page' => 40,
		),
		'LDR' => array(
			'title'   => 'Low Density Residential',
			'purpose' => 'A variety of low-rise homes, generally limited to 1 or 2 units.',
			'uses'    => array( 'Single-detached homes, including secondary suites, carriage houses and clustered housing', 'Duplexes, including secondary suites', 'Townhouses' ),
			'height'  => 'Low-rise, up to 3 storeys',
			'section' => '2.9', 'page' => 42,
		),
		'C' => array(
			'title'   => 'Commercial',
			'purpose' => 'Commercial and mixed uses, including retail, services, offices and housing, in low and mid-rise buildings.',
			'uses'    => array( 'Commercial, including office, retail and services', 'Mixed-use buildings', 'Institutional', 'Ground-level live-work units' ),
			'height'  => 'Low-rise to mid-rise, up to 4 storeys',
			'section' => '2.10', 'page' => 44,
		),
		'IND' => array(
			'title'   => 'Industrial',
			'purpose' => 'Keeps land for a range of industry, such as aerospace, aggregate processing, agricultural supply, distribution, manufacturing, research and warehousing, in low-rise buildings.',
			'uses'    => array( 'Industrial (the main use)', 'Commercial, office or retail directly tied to the industrial use', 'Caretaker units' ),
			'height'  => 'Low-rise, up to 3 storeys, with taller ceilings for industrial use',
			'section' => '2.11', 'page' => 46,
		),
		'BP' => array(
			'title'   => 'Business Park',
			'purpose' => 'A mix of employment uses suited to a business park, such as equipment sales, light production, offices, showrooms and storage, plus new kinds of work like labs and studios.',
			'uses'    => array( 'Commercial, retail, research, technology and biotechnology', 'Limited convenience retail and restaurants serving local workers', 'Some light industry where appropriate', 'Caretaker units' ),
			'height'  => 'Low-rise, up to 3 storeys, with taller ceilings for business park or industrial use',
			'section' => '2.12', 'page' => 48,
		),
		'INS' => array(
			'title'   => 'Educational / Institutional',
			'purpose' => 'Land for schools, government buildings and other institutions, which may include social housing where appropriate.',
			'uses'    => array( 'Institutional and educational', 'Related housing', 'Parks and open space', 'Related recreation' ),
			'height'  => 'Low-rise to mid-rise, up to 4 storeys',
			'section' => '2.13', 'page' => 50,
		),
		'TC' => array(
			'title'   => 'Tourist Commercial',
			'purpose' => 'Supports the local economy and a sense of place with tourist accommodation, services, amenities and public spaces.',
			'uses'    => array( 'Hotels and resorts', 'Services and amenities', 'Commercial and residential uses tied to tourism' ),
			'height'  => 'Low-rise to mid-rise, up to 4 storeys',
			'section' => '2.14', 'page' => 52,
		),
		'RR' => array(
			'title'   => 'Rural Residential',
			'purpose' => 'Supports farming, other land-intensive uses and home-based business suited to rural land, as well as housing.',
			'uses'    => array( 'Single-detached homes, including secondary suites and carriage houses', 'Small-scale agriculture and home industry' ),
			'height'  => 'Low-rise, up to 3 storeys',
			'section' => '2.15', 'page' => 54,
		),
		'RL' => array(
			'title'   => 'Resource Land',
			'purpose' => 'Land for resource extraction, forestry and agriculture, with parks and open space during or after extraction.',
			'uses'    => array( 'Natural resource extraction and forestry', 'Recreation', 'Agriculture', 'Parks and open space' ),
			'height'  => 'Low-rise, up to 3 storeys',
			'section' => '2.16', 'page' => 56,
		),
		'AG' => array(
			'title'   => 'Agriculture',
			'purpose' => 'Encourages diverse, successful and adaptable farming.',
			'uses'    => array( 'Agriculture', 'Farm housing (principal and secondary farm dwellings)', 'Farm-related retail' ),
			'height'  => 'Low-rise, up to 3 storeys',
			'section' => '2.17', 'page' => 58,
		),
		'NPP' => array(
			'title'   => 'Natural Areas and Public Parks',
			'purpose' => 'Land for conservation and public recreation.',
			'uses'    => array( 'Public parks and greenspace', 'Protected natural areas and private greenspace', 'Low-impact recreation' ),
			'height'  => 'Low-rise, up to 3 storeys (buildings only in government-owned parks)',
			'section' => '2.18', 'page' => 60,
		),
		'CDA' => array(
			'title'   => 'Comprehensive Development Area',
			'purpose' => 'Large sites whose future use will be planned in detail later, in line with the City\'s growth concept and protecting visually prominent, hillside and environmentally sensitive areas.',
			'uses'    => array( 'To be set through further study' ),
			'height'  => 'To be set through further study',
			'section' => '2.19', 'page' => 62,
		),
	),

	/* GIS codes that share one description. */
	'aliases' => array( 'GNC' => 'NC', 'GPNC' => 'NC', 'LHNC' => 'NC', 'RVNC' => 'NC', 'SSNC' => 'NC' ),

	/* Development permit areas. "dpa_layer" names match the address lookup. */
	'dpas' => array(
		'Slope' => array(
			'title'    => 'Hillside DPA',
			'why'      => 'Keeps development on steep land safe from hazards like slides and erosion, and protects hillside landscapes.',
			'applies'  => 'Slopes of 20% or more over at least 10 metres, new slopes that steep, multi-tier retaining walls, and any retaining wall over 2.5 metres. Building on slopes over 30% is discouraged.',
			'exempt'   => 'Usually not needed for parcels under 1 hectare with less than 10% hillside, interior or same-footprint renovations, fences, and a single retaining wall under 2.5 metres. The City confirms exemptions.',
			'section'  => '4.9', 'page' => 166,
		),
		'Aquatic ecosystem' => array(
			'title'    => 'Aquatic Ecosystem DPA',
			'why'      => 'Protects creeks, wetlands, the lakeshore and the land beside them, and helps manage flooding and erosion.',
			'applies'  => 'Land mapped on OCP Schedule 4. Buffers from sensitive water features are generally 30 metres unless an environmental professional recommends otherwise.',
			'exempt'   => 'Usually not needed for renovations that keep the same footprint and do not disturb the streamside area, or where the area is already protected and fenced. The City confirms exemptions.',
			'section'  => '4.10', 'page' => 173,
		),
		'Terrestrial ecosystem' => array(
			'title'    => 'Sensitive Terrestrial Ecosystem DPA',
			'why'      => 'Protects rare and fragile upland habitats and wildlife corridors in the central Okanagan.',
			'applies'  => 'Land mapped on OCP Schedule 4 as having upland environmental value.',
			'exempt'   => 'Usually not needed for renovations that add no more than 10 square metres of footprint, or where a qualified professional confirms the habitat is already gone. The City confirms exemptions.',
			'section'  => '4.11', 'page' => 178,
		),
		'Wildfire interface' => array(
			'title'    => 'Wildfire Interface DPA',
			'why'      => 'Reduces wildfire risk to new homes near forests and large parks, using FireSmart principles.',
			'applies'  => 'New homes and large residential additions on land mapped on OCP Schedule 3. Expect a wildfire hazard assessment and fire-resistant roofing, siding, vents and landscaping.',
			'exempt'   => 'Usually not needed for accessory buildings up to 10 square metres, or where the owner registers a covenant to build to the guidelines. The City confirms exemptions.',
			'section'  => '4.12', 'page' => 181,
		),
		'Form and character' => array(
			'title'    => 'Form and Character DPA',
			'why'      => 'Shapes the look, layout and street experience of commercial, industrial, multi-family and centre developments.',
			'applies'  => 'New buildings and larger changes in commercial, industrial, business park, urban centre, neighbourhood centre and multi-family areas.',
			'exempt'   => 'Usually not needed for interior renovations that do not change parking, or minor exterior repairs that keep the building\'s look. Small additions can also be exempt. The City confirms exemptions.',
			'section'  => '4.3 to 4.8', 'page' => 135,
		),
	),

	/* Which form and character guidelines apply, by designation. */
	'form_character' => array(
		'C'       => array( 'Commercial DPA guidelines', '4.3', 135 ),
		'IND'     => array( 'Industrial and Business Park DPA guidelines', '4.4', 139 ),
		'BP'      => array( 'Industrial and Business Park DPA guidelines', '4.4', 139 ),
		'WUC-MUC' => array( 'Westbank Urban Centre DPA guidelines', '4.5', 145 ),
		'WUC-CC'  => array( 'Westbank Urban Centre DPA guidelines', '4.5', 145 ),
		'WUC-RS'  => array( 'Westbank Urban Centre DPA guidelines', '4.5', 145 ),
		'BUC'     => array( 'Boucherie Urban Centre DPA guidelines', '4.6', 151 ),
		'NC'      => array( 'Neighbourhood Centre DPA guidelines', '4.7', 157 ),
		'MDR'     => array( 'Multiple Family and Intensive Residential DPA guidelines', '4.8', 163 ),
		'LDR'     => array( 'Multiple Family and Intensive Residential DPA guidelines (townhouses and three or more units)', '4.8', 163 ),
	),

	/* Targets and projections from Section 1.5 and 1.6. */
	'targets' => array(
		'population' => array(
			'years'  => array( 2016, 2021, 2030, 2040, 2050 ),
			'values' => array( 33752, 36085, 41961, 48223, 54147 ),
			'source' => 'Table 1, Population Projection by Cohort (page 8). Projections from the 2021 Colliers Real Estate Inventory and Growth Projections report, updated with 2021 Census data.',
			'page'   => 8,
		),
		'seniors_2040_pct'  => 27,
		'new_residents_2040'=> 12000,
		'housing' => array(
			'units_needed'      => 10290,
			'period'            => '2021 to 2041',
			'per_year'          => 515,
			'for_growth'        => 8066,
			'unmet_need'        => 2224,
			'in_progress_2021'  => 2902,
			'still_needed'      => 7388,
			'source'            => 'Section 1.5 Housing Projections (pages 9 to 10), from the City\'s 2024 Housing Needs Report: Interim Update.',
			'page'              => 9,
		),
		'centres' => array(
			'rows' => array(
				array( 'Westbank Urban Centre: Mixed-Use Corridor', 600, 1559 ),
				array( 'Westbank Urban Centre: Commercial Core', 833, 2167 ),
				array( 'Westbank Urban Centre: Residential Shoulder', 2084, 5417 ),
				array( 'Boucherie Urban Centre', 1531, 3981 ),
				array( 'Goats Peak', 1771, 4606 ),
				array( 'Gellatly Village', 782, 2033 ),
				array( 'Smith Creek / Shannon Lake', 650, 1691 ),
				array( 'Rose Valley', 949, 2468 ),
				array( 'Lakeview Heights', 281, 731 ),
				array( 'Future planned development', 2953, 7678 ),
			),
			'total'  => array( 12434, 32331 ),
			'note'   => 'The OCP describes these as a maximum build scenario that over-projects on purpose for planning. Lakeview Heights excludes about 300 units already planned there.',
			'source' => 'Table 2, Potential Housing Distribution within Centres (page 12).',
			'page'   => 12,
		),
		'industrial' => array(
			'designated_2021_ha' => 208,
			'demand_2030_ha'     => 59,
			'demand_2040_ha'     => 92,
			'source'             => 'Section 1.5 Economy (page 15).',
			'page'               => 15,
		),
	),

	/* OCP schedules (maps). */
	'schedules' => array(
		array( 'n' => 1, 'title' => 'Land Use Plan', 'url' => 'https://www.westkelownacity.ca/media/misp4f3q/0300-official-community-plan-schedule-1.pdf' ),
		array( 'n' => 2, 'title' => 'Community Greenbelt and Greenway Concept', 'url' => 'https://www.westkelownacity.ca/media/cltopkpi/0300-official-community-plan-schedule-2.pdf' ),
		array( 'n' => 3, 'title' => 'Hillside and Wildfire Interface Development Permit Areas', 'url' => 'https://www.westkelownacity.ca/media/r3od1ope/0300-official-community-plan-schedule-3.pdf' ),
		array( 'n' => 4, 'title' => 'Aquatic and Sensitive Terrestrial Ecosystem Development Permit Areas', 'url' => 'https://www.westkelownacity.ca/media/rstf4cbx/0300-official-community-plan-schedule-4.pdf' ),
		array( 'n' => 5, 'title' => 'Future Road Network', 'url' => 'https://www.westkelownacity.ca/media/w5fp0sys/0300-official-community-plan-schedule-5.pdf', 'note' => 'tmp' ),
		array( 'n' => 6, 'title' => 'Future Transit Network', 'url' => 'https://www.westkelownacity.ca/media/51zdi14p/0300-official-community-plan-schedule-6.pdf', 'note' => 'tmp' ),
		array( 'n' => 7, 'title' => 'Future Bicycle Network', 'url' => 'https://www.westkelownacity.ca/media/czflbzrf/0300-official-community-plan-schedule-7.pdf', 'note' => 'tmp' ),
		array( 'n' => 8, 'title' => 'Future Pedestrian Network', 'url' => 'https://www.westkelownacity.ca/media/hxcn0r5m/0300-official-community-plan-schedule-8.pdf', 'note' => 'tmp' ),
	),
	'tmp_note' => 'The OCP notes these transportation maps will be updated when the City finishes its Transportation Master Plan.',
);
