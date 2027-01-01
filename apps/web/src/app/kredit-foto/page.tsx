import type { Metadata } from "next";
import styles from "../bukti/proof.module.css";

export const metadata: Metadata = { title: "Kredit foto | Nouvo Indonesia" };

const CREDITS = [
  {
    "subject": "a red and black Yamaha Nouvo 135 parked by a folding gate",
    "author": "Kevmille",
    "license": "CC BY-SA 3.0",
    "page": "https://commons.wikimedia.org/wiki/File:Nouvo_135_2008.jpg"
  },
  {
    "subject": "a blue Yamaha Nouvo 115 on its centre stand",
    "author": "Zulfaizy",
    "license": "CC BY-SA 3.0",
    "page": "https://commons.wikimedia.org/wiki/File:Nouvo_115_2007.jpg"
  },
  {
    "subject": "a silver Yamaha Nouvo 115 with a rear box, seen from the side",
    "author": "Khaosaming",
    "license": "CC BY-SA 3.0",
    "page": "https://commons.wikimedia.org/wiki/File:Yamaha_Nouvo_115cc_Thailand_Right.jpg"
  },
  {
    "subject": "hands opening the fuel cap of a red moped below its handlebars",
    "author": "Shixart1985",
    "license": "CC BY 2.0",
    "page": "https://commons.wikimedia.org/wiki/File:Bike_repair_is_taking_place_in_a_workshop_with_focus_on_fixing_handlebars_and_adjusting_components.jpg"
  },
  {
    "subject": "an empty road running straight into a steep green valley under big clouds",
    "author": "Vyacheslav Argenberg",
    "license": "CC BY 4.0",
    "page": "https://commons.wikimedia.org/wiki/File:Snostskali_Valley,_Mountain_road,_Khevi,_Georgia.jpg"
  },
  {
    "subject": "sun rising over a dense field of festival tents",
    "author": "Bryn Holmes",
    "license": "CC BY-SA 2.0",
    "page": "https://commons.wikimedia.org/wiki/File:Brown_campsite,_Reading_Festival_2017_-_geograph.org.uk_-_7428069.jpg"
  },
  {
    "subject": "a narrow road heading across a dry plain toward snow capped mountains",
    "author": "This Photo was taken by Timothy A. Gonsalves. Feel free to use my photos, but pl",
    "license": "CC BY-SA 4.0",
    "page": "https://commons.wikimedia.org/wiki/File:Road_Padum_Zanskar_Range_Jun24_A7CR_00818.jpg"
  },
  {
    "subject": "serpentine road climbing a crater cliff with clouds spilling over",
    "author": "ZeevStein",
    "license": "CC BY-SA 4.0",
    "page": "https://commons.wikimedia.org/wiki/File:%D7%9E%D7%9B%D7%AA%D7%A9_%D7%A8%D7%9E%D7%95%D7%9F_-_%D7%92%D7%9C%D7%99%D7%A9%D7%AA_%D7%A2%D7%A0%D7%A0%D7%99%D7%9D_(cropped).jpg"
  },
  {
    "subject": "festival stage light beams over a big crowd at night",
    "author": "PinkBeachPlanet",
    "license": "CC BY-SA 4.0",
    "page": "https://commons.wikimedia.org/wiki/File:Beach-Please-2022-crowd-stage-lights-night-performance.jpg"
  },
  {
    "subject": "shoppers at an outdoor vegetable stall under green awnings",
    "author": "Touam (Hervé Agnoux)",
    "license": "CC BY-SA 4.0",
    "page": "https://commons.wikimedia.org/wiki/File:Matin_ensoleill%C3%A9_au_march%C3%A9_de_la_Terrasse.jpg"
  },
  {
    "subject": "hands pulling a wooden squeegee across a red-inked silkscreen frame",
    "author": "Ahmad Ali Karim",
    "license": "CC0",
    "page": "https://commons.wikimedia.org/wiki/File:Screen_printing_demonstration_at_TEDxUTM.jpg"
  },
  {
    "subject": "piles of colourful leather babouche slippers at a Moroccan market",
    "author": "Pitchoon76",
    "license": "CC BY-SA 4.0",
    "page": "https://commons.wikimedia.org/wiki/File:Traditional_Moroccan_shoes_called_%22babouches%22.JPG"
  },
  {
    "subject": "pliers, wrenches and screwdrivers hung on a perforated pegboard wall",
    "author": "Shixart1985",
    "license": "CC BY 2.0",
    "page": "https://commons.wikimedia.org/wiki/File:Various_tools_hanging_on_a_pegboard_in_a_workshop_setting_with_natural_light_filtering_in.jpg"
  },
  {
    "subject": "a silkscreen frame lifted from a fresh red print on a hinged press in a busy studio",
    "author": "Manolis Angelakis",
    "license": "CC BY 4.0",
    "page": "https://commons.wikimedia.org/wiki/File:OSCAL_2017_silkscreen_printed_materials_29.jpg"
  },
  {
    "subject": "coworking room with long timber tables, office chairs and a window bench",
    "author": "Hipersyl",
    "license": "CC BY-SA 4.0",
    "page": "https://commons.wikimedia.org/wiki/File:Cowork_Videmonte.jpg"
  },
  {
    "subject": "round restaurant table laid with a white cloth beneath an arched window",
    "author": "Basile Morin",
    "license": "CC BY-SA 4.0",
    "page": "https://commons.wikimedia.org/wiki/File:White_tablecloth_on_restaurant_table_at_Amantaka_luxury_Resort_%26_Hotel_in_Luang_Prabang_Laos.jpg"
  },
  {
    "subject": "the fanned pages of an open book in shallow focus, black and white",
    "author": "Bibliothek Wissenschaftspark Albert Einstein",
    "license": "CC BY-SA 4.0",
    "page": "https://commons.wikimedia.org/wiki/File:Open_Book_b%26w.jpg"
  },
  {
    "subject": "the silver wire spiral of an open grid notebook in close up, shallow focus",
    "author": "Dietmar Rabich",
    "license": "CC BY-SA 4.0",
    "page": "https://commons.wikimedia.org/wiki/File:Spiralbinder%C3%BCcken_--_2022_--_9722.jpg"
  },
  {
    "subject": "hand tools arranged in a circle on white: hammer, pliers, wrenches, screwdrivers",
    "author": "Franz van Duns",
    "license": "CC BY-SA 4.0",
    "page": "https://commons.wikimedia.org/wiki/File:DIY_means_choosing_the_right_tool_for_the_purpose_-_a_watchmaker%27s_nightmare.jpg"
  },
  {
    "subject": "workbench covered with spanners and tools beneath a window",
    "author": "Petar Milošević",
    "license": "CC BY-SA 4.0",
    "page": "https://commons.wikimedia.org/wiki/File:Railway_workshop_museum_exhibition_in_Ljubljana,_Slovenia.jpg"
  },
  {
    "subject": "empty highway curving through desert cliffs and scrub",
    "author": "DXR",
    "license": "CC BY-SA 3.0",
    "page": "https://commons.wikimedia.org/wiki/File:Utah_State_Route_24,_Near_Mile_92_view_in_Direction_North-West_110814_2.jpg"
  },
  {
    "subject": "zebra crossing and painted road markings seen from directly above, yellow taxi",
    "author": "Dllu",
    "license": "CC BY-SA 4.0",
    "page": "https://commons.wikimedia.org/wiki/File:Crosswalk_of_Market_at_Third,_San_Francisco.jpg"
  }
];

export default function Page() {
  return (
    <main className={styles.page}>
      <h1 className={styles.title}>Kredit foto</h1>
      <p>Foto di kartu adalah foto contoh dari Wikimedia Commons, dipotong agar pas dengan kartu.</p>
      <ul>
        {CREDITS.map((c) => (
          <li key={c.page}>
            <a href={c.page}>{c.subject}</a> oleh {c.author} ({c.license})
          </li>
        ))}
      </ul>
    </main>
  );
}
