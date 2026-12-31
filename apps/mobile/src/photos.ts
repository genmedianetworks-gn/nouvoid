// Foto contoh dari Wikimedia Commons (kredit: halaman web /kredit-foto). Ganti dengan foto komunitas.
export const PHOTOS = [
  'https://upload.wikimedia.org/wikipedia/commons/thumb/4/42/Bike_repair_is_taking_place_in_a_workshop_with_focus_on_fixing_handlebars_and_adjusting_components.jpg/960px-Bike_repair_is_taking_place_in_a_workshop_with_focus_on_fixing_handlebars_and_adjusting_components.jpg',
  'https://upload.wikimedia.org/wikipedia/commons/thumb/5/58/Snostskali_Valley%2C_Mountain_road%2C_Khevi%2C_Georgia.jpg/960px-Snostskali_Valley%2C_Mountain_road%2C_Khevi%2C_Georgia.jpg',
  'https://upload.wikimedia.org/wikipedia/commons/thumb/7/70/Brown_campsite%2C_Reading_Festival_2017_-_geograph.org.uk_-_7428069.jpg/960px-Brown_campsite%2C_Reading_Festival_2017_-_geograph.org.uk_-_7428069.jpg',
  'https://upload.wikimedia.org/wikipedia/commons/thumb/8/8d/Road_Padum_Zanskar_Range_Jun24_A7CR_00818.jpg/960px-Road_Padum_Zanskar_Range_Jun24_A7CR_00818.jpg',
  'https://upload.wikimedia.org/wikipedia/commons/thumb/0/03/%D7%9E%D7%9B%D7%AA%D7%A9_%D7%A8%D7%9E%D7%95%D7%9F_-_%D7%92%D7%9C%D7%99%D7%A9%D7%AA_%D7%A2%D7%A0%D7%A0%D7%99%D7%9D_%28cropped%29.jpg/960px-%D7%9E%D7%9B%D7%AA%D7%A9_%D7%A8%D7%9E%D7%95%D7%9F_-_%D7%92%D7%9C%D7%99%D7%A9%D7%AA_%D7%A2%D7%A0%D7%A0%D7%99%D7%9D_%28cropped%29.jpg',
  'https://upload.wikimedia.org/wikipedia/commons/thumb/8/85/Beach-Please-2022-crowd-stage-lights-night-performance.jpg/960px-Beach-Please-2022-crowd-stage-lights-night-performance.jpg',
  'https://upload.wikimedia.org/wikipedia/commons/thumb/4/4b/Cowork_Videmonte.jpg/960px-Cowork_Videmonte.jpg',
  'https://upload.wikimedia.org/wikipedia/commons/thumb/d/dd/White_tablecloth_on_restaurant_table_at_Amantaka_luxury_Resort_%26_Hotel_in_Luang_Prabang_Laos.jpg/960px-White_tablecloth_on_restaurant_table_at_Amantaka_luxury_Resort_%26_Hotel_in_Luang_Prabang_Laos.jpg',
  'https://upload.wikimedia.org/wikipedia/commons/thumb/2/2f/Matin_ensoleill%C3%A9_au_march%C3%A9_de_la_Terrasse.jpg/960px-Matin_ensoleill%C3%A9_au_march%C3%A9_de_la_Terrasse.jpg',
  'https://upload.wikimedia.org/wikipedia/commons/thumb/4/4a/Screen_printing_demonstration_at_TEDxUTM.jpg/960px-Screen_printing_demonstration_at_TEDxUTM.jpg',
  'https://upload.wikimedia.org/wikipedia/commons/thumb/5/5c/Traditional_Moroccan_shoes_called_%22babouches%22.JPG/960px-Traditional_Moroccan_shoes_called_%22babouches%22.JPG',
  'https://upload.wikimedia.org/wikipedia/commons/thumb/8/87/Various_tools_hanging_on_a_pegboard_in_a_workshop_setting_with_natural_light_filtering_in.jpg/960px-Various_tools_hanging_on_a_pegboard_in_a_workshop_setting_with_natural_light_filtering_in.jpg',
  'https://upload.wikimedia.org/wikipedia/commons/thumb/c/c4/OSCAL_2017_silkscreen_printed_materials_29.jpg/960px-OSCAL_2017_silkscreen_printed_materials_29.jpg',
];

/** Foto yang sama untuk kunci yang sama. */
export function photoFor(key: string) {
  const sum = [...key].reduce((total, letter) => total + letter.charCodeAt(0), 0);
  return { uri: PHOTOS[sum % PHOTOS.length], headers: { 'User-Agent': 'NouvoApp/1.0' } };
}
