const fs = require('node:fs');
const paths = ['database/data/research_icar_fuso.json', 'database/data/research_vinfast.json', 'database/data/research_lynk_xpeng.json'];
const models = paths.flatMap(path => JSON.parse(fs.readFileSync(path, 'utf8').replace(/^\uFEFF/, '')).models);
const notes = {
    'iCAR V23': 'Published as iCAUR V23 in the Philippines. Model-wide palette; confirm the color for the selected variant.',
    'iCAR V27': 'Published as iCAUR V27. Variants: Classic, Premium, Flagship. Model-wide palette; confirm trim/color availability.',
    'VinFast VF 3': 'Published PH color choices. Reservation choices and stock may vary by model year.',
    'VinFast VF 6': 'Variants: Eco, Plus. Published model-wide palette; confirm the selected trim/color and stock.',
    'VinFast VF 7': 'Variants: Eco, Plus. Published model-wide palette; confirm the selected trim/color and stock.',
    'Lynk & Co 01 PHEV': 'Earlier PH distributor palette. Confirm current model and color availability with the dealer.',
    'Lynk & Co 02 E-SUV': 'Current PH model-wide palette. Confirm the selected trim/color and stock.',
    'Lynk & Co 03+ Sports Sedan': 'Earlier PH distributor palette. Confirm current model and color availability with the dealer.',
    'Lynk & Co 05 AWD': 'Earlier PH model. Local exterior colors were not published; confirm model and paint availability with the dealer.',
    'Lynk & Co 06 SUV': 'Earlier PH distributor palette. Confirm current model and color availability with the dealer.',
    'Lynk & Co 08 EM-P': 'Current PH model-wide palette. Confirm the selected trim/color and stock.',
    'XPENG L03': 'PH model/brochure palette. Color availability varies by variant; confirm the selected trim.',
    'XPENG X9': 'PH brochure-confirmed colors. The webpage also shows Silver Frost; confirm that additional color with the dealer.',
};
for (const model of models) {
    model.checked_at = '2026-10-21';
    model.reference_kind = 'current_ph';
    if (model.brand === 'FUSO') {
        model.notes = model.colors.length
            ? 'White is documented on a 2023 PH event vehicle. Confirm current cab/body paint options with the dealer.'
            : 'PH paint options are not published. Confirm the actual cab/body color with the dealer.';
        if (model.name.includes('Commute') || model.name.includes('Express') || model.name.includes('Cruise')) {
            model.notes += ' Bodywork may be specified separately.';
        }
        if (model.name.includes('FE85-S')) model.reference_kind = 'prior_ph';
    } else if (notes[model.name]) {
        model.notes = notes[model.name];
    } else if (model.brand === 'VINFAST') {
        model.notes = 'Published PH model-wide palette. Reservation choices and stock may vary by model year.';
    }
    if (model.brand === 'LYNK & CO' && ['01 PHEV', '03+ Sports Sedan', '05 AWD', '06 SUV'].some(name => model.name === 'Lynk & Co ' + name)) model.reference_kind = 'prior_ph';
}
const data = { checked_at: '2026-10-21', models };
fs.writeFileSync('database/data/vehicle_catalog_supplement.json', JSON.stringify(data, null, 2) + '\n');
console.log(`Prepared ${models.length} model entries and ${models.reduce((sum, model) => sum + model.colors.length, 0)} published model/color combinations.`);
