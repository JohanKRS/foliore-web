/** Sections keep related kinds of lettering together without making them separate filters. */
export const LETTERING = {
  forms: ['typographic', 'interlock', 'modular', 'monoline', 'condensed', 'extended', 'didone', 'slab', 'humanist', 'reversecontrast', 'splitserif'],
  hand: ['handlettered', 'brushscript', 'signpaint', 'copperplate', 'blackletter', 'uncial', 'ligatures', 'quill', 'marker', 'chalk', 'cartoon', 'cordel'],
  surface: ['materialtype', 'incised', 'stitched', 'vine', 'blindemboss', 'foilstamp', 'inflated', 'liquidmetal', 'frosted', 'fractured'],
  graphic: ['calligram', 'outline', 'ribbon', 'stencil', 'isometric', 'dotmatrix', 'typewriter', 'psychetype'],
};

/** The style tags (CoverDesign::TAGS), grouped calmly for quick scanning and mixing. */
export const TAG_GROUPS = [
  { key: 'editorial', tags: ['classic', 'editorial', 'clothbound', 'letterpress', 'retro', 'victorian', 'baroque', 'renaissance', 'romantic', 'illuminated', 'miniature',
    'artscrafts', 'tarot', 'pulp'] },
  { key: 'movements', tags: ['artnouveau', 'artdeco', 'bauhaus', 'constructivist', 'futurist', 'cubist', 'modernist', 'retrofuturist', 'popart', 'psychedelic', 'memphis',
    'brutalist', 'streetart', 'zine'] },
  { key: 'lettering', tags: Object.values(LETTERING).flat() },
  { key: 'medium', tags: ['illustrated', 'painterly', 'impressionist', 'expressionist', 'gouache', 'watercolour', 'inkwash', 'charcoal', 'lineart', 'engraving', 'printmaking',
    'screenprint', 'woodblock', 'risograph', 'cyanotype', 'folkart', 'stainedglass', 'mosaic', 'embroidery', 'marbled', 'collage', 'papercut', 'comics', 'manga', 'airbrush',
    'pixel', 'photographic', 'scratchboard', 'clay', 'lithograph', 'batik', 'longexposure', 'diorama'] },
  { key: 'composition', tags: ['centered', 'fullbleed', 'macro', 'silhouette', 'doubleexposure', 'window', 'portrait', 'stilllife', 'aerial', 'horizon', 'bigtype', 'frame',
    'bands', 'split', 'grid', 'pattern', 'interleave', 'orbit', 'cascade', 'echo', 'negative', 'fold'] },
  { key: 'mood', tags: ['gothic', 'noir', 'darkacademia', 'cinematic', 'ethereal', 'celestial', 'botanical', 'cartographic', 'minimal', 'abstract', 'surreal', 'playful',
    'pastel', 'earthy', 'jeweltones', 'duotone', 'monochrome', 'neon', 'fluoro', 'mineral'] },
];
/** One-click combinations shown first in the style picker (CoverPresets::BUILTINS). */
export const STYLE_COMBOS = [
  { key: 'hybrid', tags: ['editorial', 'pulp', 'painterly', 'neon'] },
  { key: 'acidPress', tags: ['interlock', 'comics', 'screenprint', 'fluoro'] },
  { key: 'orbitalFlight', tags: ['cinematic', 'orbit', 'modular', 'fullbleed'] },
  { key: 'cutSignal', tags: ['typographic', 'condensed', 'echo', 'duotone'] },
  { key: 'carvedSaga', tags: ['uncial', 'scratchboard', 'portrait', 'jeweltones'] },
  { key: 'skyGeometry', tags: ['monoline', 'surreal', 'horizon', 'minimal'] },
  { key: 'strata', tags: ['photographic', 'macro', 'materialtype', 'mineral'] },
  { key: 'electricScript', tags: ['brushscript', 'longexposure', 'noir'] },
  { key: 'softRelief', tags: ['clay', 'inflated', 'playful', 'pastel'] },
  { key: 'paperTheatre', tags: ['diorama', 'papercut', 'interleave'] },
  { key: 'midnightJazz', tags: ['signpaint', 'lithograph', 'cascade'] },
  { key: 'hiddenFigure', tags: ['negative', 'silhouette', 'minimal', 'duotone'] },
  { key: 'stoneArchive', tags: ['incised', 'classic', 'baroque'] },
  { key: 'wildSilk', tags: ['batik', 'botanical', 'ligatures'] },
  { key: 'splitCity', tags: ['fold', 'brutalist', 'stencil'] },
  { key: 'chromeDream', tags: ['liquidmetal', 'airbrush', 'neon'] },
  { key: 'ribbonDance', tags: ['ribbon', 'abstract', 'memphis'] },
  { key: 'cordelPrint', tags: ['cordel', 'printmaking', 'duotone'] },
  { key: 'velvetNight', tags: ['didone', 'foilstamp', 'noir', 'macro'] },
  { key: 'concreteDream', tags: ['isometric', 'brutalist', 'aerial'] },
  { key: 'secretFile', tags: ['typewriter', 'photographic', 'collage'] },
  { key: 'flowerStitch', tags: ['stitched', 'vine', 'clothbound'] },
  { key: 'rockGig', tags: ['psychetype', 'risograph', 'popart'] },
  { key: 'tornGlass', tags: ['frosted', 'fractured', 'portrait'] },
  { key: 'wordPicture', tags: ['calligram', 'typographic', 'minimal'] },
  { key: 'collector', tags: ['classic', 'printmaking', 'letterpress'] },
  { key: 'swiss', tags: ['modernist', 'typographic', 'monochrome'] },
  { key: 'noir', tags: ['noir', 'cinematic', 'minimal'] },
  { key: 'surrealPop', tags: ['editorial', 'screenprint', 'surreal'] },
  { key: 'literary', tags: ['editorial', 'bigtype', 'duotone'] },
  { key: 'darkAcademia', tags: ['darkacademia', 'clothbound', 'stilllife'] },
  { key: 'gothicEngraving', tags: ['gothic', 'victorian', 'engraving'] },
  { key: 'fairyTale', tags: ['folkart', 'gouache', 'frame'] },
  { key: 'epicFantasy', tags: ['romantic', 'painterly', 'horizon'] },
  { key: 'pulpSciFi', tags: ['pulp', 'retrofuturist', 'airbrush'] },
  { key: 'celestialMap', tags: ['celestial', 'cartographic', 'lineart'] },
  { key: 'goldenDeco', tags: ['artdeco', 'centered', 'jeweltones'] },
  { key: 'tarotCard', tags: ['tarot', 'artnouveau', 'frame'] },
  { key: 'ukiyo', tags: ['woodblock', 'inkwash', 'minimal'] },
  { key: 'botanicalPlate', tags: ['botanical', 'watercolour', 'centered'] },
  { key: 'photoThriller', tags: ['photographic', 'silhouette', 'duotone'] },
  { key: 'bauhausPoster', tags: ['bauhaus', 'constructivist', 'bigtype'] },
  { key: 'punkZine', tags: ['zine', 'collage', 'risograph'] },
  { key: 'oldMaster', tags: ['renaissance', 'baroque', 'portrait'] },
  { key: 'softWatercolour', tags: ['watercolour', 'pastel', 'ethereal'] },
];

// Everyday descriptions, genres and associations that may not appear in the
// translated catalogue. Each line expands a family of tags together.
const associations = [
  ['interleave', 'letras título arte imagem ilustração fazem encaixe camadas sobreposição entrelaça atravessam integrada junto lettering letters artwork image through layers embedded'],
  ['calligram materialtype', 'letras texto título forma desenho imagem silhueta composição compõem feito desenha objeto lettering shape picture'],
  ['handlettered copperplate brushscript', 'assinatura assinado rubrica cursivo mão signature penmanship cursive caligrafia firma escritura escrita manuscrita 签名 署名 автограф'],
  ['artnouveau vine ligatures psychetype', 'orgânico orgânica orgânicas curvas onduladas curvo arabescos floreios organic curvy flowing wavy sinueux kurven 曲线 曲線'],
  ['brushscript charcoal lineart quill', 'esboço esboçado traços lápis rascunho rabisco sketch sketches sketchbook pencil doodle boceto crayon croquis skizze schizzo 素描 スケッチ набросок'],
  ['liquidmetal foilstamp', 'cromado metal prata metálico metálicas polido reflexo shiny chrome metallic silver métal metallo 銀 铬 금속 металл'],
  ['clay papercut diorama', 'recortado recortes papel dobradura origami recortada camadas teatro paper cardboard cutout miniature 切り絵 折り紙 剪纸 бумага'],
  ['materialtype frosted fractured', 'geada gelo vidro congelado congelada frio gelado gelada cristal ice frozen cold icy frost hielo glace eis ghiaccio 冰 氷 얼음 лёд'],
  ['materialtype longexposure', 'letras chamas fogo ardente chama faíscas faísca brasa fire flame flames burning fuego feu feuer fuoco 火 炎 불 огонь'],
  ['earthy mineral horizon', 'deserto areia arido dunas terra ocre pó poeira desert sand dunes wasteland desertico désert wüste 砂漠 沙漠 صحراء пустыня'],
  ['cyanotype marbled inkwash', 'ondas onda ondulação oceano mar marinho aquático azul água ocean sea waves seafoam water blue mer onde wellen mare 海 水 波 바다 море'],
  ['minimal negative', 'limpa poucos elementos reduzido essencial simplicidade silêncio branco clean spare quiet negative whitespace minimaliste'],
  ['mineral marbled macro materialtype', 'textura texturas rachado grãos partículas erosão poeira textured cracked dust texture particles 粒子 微粒子'],
  ['modular isometric grid', 'geométrica geometria geométrico geométricas formas labirinto labiríntico ângulos geometric geometry angular maze abstract labyrinthe geometrie 幾何 几何 迷路'],
  ['dotmatrix echo fractured', 'glitch estática interferência distorção distorcido falha ruído pixelado pixels fragmentos digital noise distortion glitches störung 故障 グリッチ'],
  ['woodblock manga inkwash', 'japão japonês japonesa oriental tinta nanquim asiático japanese japan anime ink japon japonés japonais japanisch giapponese 日本 水墨 和風 일본'],
  ['inkwash miniature', 'chinês chinesa china leste asiático pincel chinese восток persa persian iran iranian oriental 中国 中国风 فارسی ایرانی'],
  ['celestial orbit cinematic', 'galaxia estrela estrelas constelação planeta céu estrelado lua viagens naves astronave cosmos universo cósmico stars galaxy spaceship starry orbital planet mond étoile stelle 星 星空 月 宇宙 별 نجوم'],
  ['noir longexposure neon', 'noite noturno noturna noturnas madrugada urbano sombra chuva molhado night nighttime shadow rain rainy nuit noche nacht notte 夜 夜景 밤 ночь ليل'],
  ['cartographic aerial isometric', 'arquitetura cidade prédios ruas urbana cidades urban skyline architecture buildings city stadt ville città 建築 建筑 도시 город'],
  ['retrofuturist orbit celestial modular', 'scifi science fiction ficção científica ficcion ciencia sf futurista futuristas futuristic space espaço espacial cosmos galáxia universo planetas spaceship orbital weltraum espace spazio espacio 宇宙 科幻 未来 太空 우주 космос فضاء'],
  ['liquidmetal dotmatrix neon longexposure', 'cyberpunk synthwave vaporwave futurista dystopia distopia digital cyber tecnologia tech eletrico eletrônico futuriste zukunft futuristico ciberpunk 赛博朋克 サイバーパンク 미래 киберпанк'],
  ['gothic scratchboard noir fractured darkacademia', 'sombrio sombria sombrios sombrias escuro escura terror medo assustador assustadora horror sobrenatural macabro sinistro trevas escuridão dark darkly gloomy moody spooky creepy scary grim eerie oscuridad oscuro oscura sombre düster dunkel paura 恐怖 ホラー 暗い 공포 ужасы темный тёмный темная тёмная 어두운 رعب مظلم'],
  ['noir photographic silhouette typewriter', 'mistério policial investigação suspense thriller crime detective misterio mystère krimi giallo ミステリー 悬疑 추리 детектив'],
  ['romantic illuminated uncial tarot', 'fantasia magia mágico mágica medieval fantasy épico épica dragão medievale encantado feiticeiro magical fairytale märchen féerique 魔法 奇幻 ファンタジー 판타지 фэнтези'],
  ['classic quill incised engraving', 'história histórico antiga antigo antiguidade época clássico ancient historical history antique historia histoire geschichte storico 古典 历史 歴史 역사 история'],
  ['pastel ethereal copperplate vine', 'romance romântico delicada romântica amor suave romcom dreamy love romantic romántico romantique zart romantisch romantico 浪漫 恋愛 로맨스 любовь'],
  ['clay playful cartoon inflated', 'divertido engraçado alegre infantil lúdico desenho fofinho fofo fofa criança humor comédia kids cute fun funny playful children niños enfant mignon kinder lustig bambini buffo 儿童 可爱 子供 かわいい 귀여운 дети'],
  ['minimal negative monoline', 'clean minimalista minimalist simples limpo limpa discreta vazio branco poucas coisas sutil leve minimalismo simple subtle quiet sparse sobrio sencillo épuré schlicht essenziale 极简 简约 シンプル 미니멀 минимализм'],
  ['baroque illuminated foilstamp clothbound didone', 'luxo elegante chique premium colecionador dourado ouro luxuoso refinado requintado ornamento opulento elegant fancy gold luxury ornate deluxe lujo luxe edel oro lusso 豪华 金色 高級 豪華 금색 роскошь'],
  ['retro pulp lithograph airbrush', 'vintage nostalgia nostálgico retrô anos antigo velha clássica poster cartaz pôster carteles affiche plakat manifesto 50s 60s 70s 80s 复古 レトロ 빈티지 ретро'],
  ['popart risograph screenprint fluoro', 'vivo vibrante colorido colorida vibrantes saturado saturada intenso cores psicodélico chamativo forte fortes impactante explosivo bright colorful colourful bold vibrant vivid acid fluo couleurs bunt colorato 彩色 カラフル 컬러 яркий'],
  ['blackletter gothic uncial', 'gótico gótica catedral religião bíblia igreja monge antigas medieval fraktur gothic church monastery gotico cathédrale gotisch mittelalter gotica 哥特 中世 ゴシック 고딕 готика'],
  ['comics cartoon manga', 'hq gibi quadrinhos desenho animado anime graphic comic historieta bande dessinée fumetti 漫画 マンガ 만화 комикс'],
  ['bigtype interlock condensed brutalist', 'letrão letrona gigante gigantes grande grandes enorme enormes grandão bold heavy huge massive oversized big impactante riesig groß grand 巨大 大文字 대형'],
  ['interleave interlock calligram materialtype negative', 'integrado integrada integrados integradas integracao encaixado encaixada misturado misturada dentro atravessa sobreposto entrelaçado entrelaçadas entrelaçados entrelaçada entrelaçar woven interwoven interlocking intertwined overlapping embedded behind overlap through integriert intégré intrecciato 重叠 穿插 重なる 겹침'],
  ['handlettered brushscript signpaint marker', 'manuscrito manuscrita cursiva caligrafia escrita mão handwritten handwriting hand drawn calligraphy script caligrafía manuscrit calligraphie handschrift kalligrafie calligrafia 手書き 手写 손글씨 рукопись'],
  ['neon fluoro', 'neon fluorescente vibrante brilha brilhante brilho luminoso luz sparkly glitter キラキラ 闪亮 luminous glow glowing fluorescent leuchtend lumineux 霓虹 ネオン 네온 неон'],
  ['duotone monochrome scratchboard', 'preto branco pb pretoebranco contraste preto-e-branco black white blanco negro noir blanc schwarz weiß bianco nero 黑白 モノクロ 흑백'],
  ['botanical vine folkart', 'natureza plantas flores floresta folhas natural floral florido florida florais florescer flowers forest nature garden bosque forêt wald blumen fiori piante 花 森林 植物 숲 цветы'],
  ['photographic cinematic', 'realista realismo fotorrealista filme cinema foto fotografia movies realistic photorealistic film photo réaliste realistisch realistico 写实 写真 映画 电影 사진 реализм'],
  ['clay diorama isometric inflated', 'tridimensional volume relevo 3d maquete miniatura miniature model dimensional 三维 立体 입체'],
  ['stainedglass frosted fractured', 'cristal vitral vidro glass verre glas vetro 玻璃 ガラス 유리'],
  ['psychetype psychedelic surreal marbled', 'viagem onírico sonho trippy weird strange psychedelic psicodélico surreal dream bizarre Traum sogno 梦 幻想 夢'],
  ['cartographic aerial', 'mapas mapa cartografia viagem geografia atlas map maps geography travel adventure aventura carte landkarte mappa 地图 地図 지도 карта'],
  ['streetart zine stencil', 'urbano rua grafite graffiti rebelde grunge punk underground spray cidade street calle rue straße strada 街头 ストリート 거리'],
  ['embroidery stitched clothbound batik', 'pano linha bordado tecido costura artesanal textile fabric thread cloth stitch tissé tissu tela stoff tessuto 织物 布 刺繍 직물'],
];

const normalise = (value) => value.normalize('NFKD').toLowerCase().replace(/(\p{Script=Latin})\p{M}+/gu, '$1')
  .normalize('NFC').replace(/ß/g, 'ss').replace(/[^\p{L}\p{M}\p{N}]+/gu, ' ').trim();
const cjk = /[\p{Script=Han}\p{Script=Hiragana}\p{Script=Katakana}\p{Script=Hangul}]/u;
const filler = new Set(('a e o as os de do da dos das um uma uns umas com em no na que tipo algo coisa coisas gostaria quero estilo estilos capa capas livro livros meio mais bem muito assim parecendo parece alguma parecido parecida como pras ' +
  'a an the and of in with like book cover style for something very el la los las un una con del para portada le les en des du avec une dans der die das und mit ein eine il lo di della i の な を に と 本 的 和 书').split(' '));

function queryWords(query) {
  let words = query.split(' ');
  if (cjk.test(query) && typeof Intl.Segmenter === 'function') {
    const segments = new Intl.Segmenter(/[ぁ-ヿ]/u.test(query) ? 'ja' : 'zh', { granularity: 'word' }).segment(query);
    words = Array.from(segments, (part) => part.segment.trim()).filter(Boolean);
  }
  const specific = words.filter((word) => !filler.has(word));
  return [...new Set(specific.length ? specific : words)].slice(0, 16);
}

// One edit, including adjacent swapped letters. Short partial terms stay literal.
function closeWord(a, b) {
  if (a.length < 5 || Math.abs(a.length - b.length) > 1) return false;
  let i = 0;
  while (i < a.length && a[i] === b[i]) i++;
  if (a.length !== b.length) return a.length > b.length ? a.slice(i + 1) === b.slice(i) : b.slice(i + 1) === a.slice(i);
  return a.slice(i + 1) === b.slice(i + 1)
    || (a[i] === b[i + 1] && a[i + 1] === b[i] && a.slice(i + 2) === b.slice(i + 2));
}

function field(values) {
  const full = [...new Set(values.filter(Boolean).map(normalise))];
  return { full, words: [...new Set(full.flatMap((value) => value.split(' ')))] };
}

/** Built once per set of dictionaries. No book data or saved combinations in this index. */
export function styleIndex(dictionaries) {
  const translations = (key) => dictionaries.map((strings) => strings[key]);
  const tags = new Map();
  for (const group of TAG_GROUPS) {
    const category = field([
      ...translations('ai.tagGroup.' + group.key),
      ...(group.key === 'lettering' ? ['letra letras fonte fontes lettering type fonts typography fuentes tipografia 字体 書体 글꼴 шрифт'] : []),
    ]);
    for (const key of group.tags) {
      const related = associations.filter(([keys]) => keys.split(' ').includes(key)).map(([, words]) => words);
      tags.set(key, {
        names: field([key, ...translations('ai.tag.' + key)]),
        hints: field(translations('ai.tagHint.' + key)),
        related: field(related),
        category,
      });
    }
  }
  const combos = new Map(STYLE_COMBOS.map(({ key }) => [key, field(translations('ai.combo.' + key))]));
  return { tags, combos };
}

function strength(field, word, fuzzy = false) {
  if (field.words.includes(word)) return 1;
  if (cjk.test(word)) return field.full.some((value) => value.includes(word)) ? 0.9 : 0;
  if (field.words.some((value) => value.startsWith(word))) return 0.8;
  if (word.length >= 4 && field.words.some((value) => value.includes(word))) return 0.65;
  if (fuzzy && field.words.some((value) => closeWord(word, value))) return 0.55;
  return 0;
}

/** Rank direct name matches first. A mix can match a phrase across several of its tags. */
export function searchStyles(index, text, presets = []) {
  const query = normalise(text).replace(/\b(?:sci fi|space opera|opera espacial)\b/g, 'scifi').replace(/\bp b\b/g, 'pb');
  if (!query) return [];
  const words = queryWords(query);
  const tags = new Map();
  const results = [];
  const rank = (item, names, weights) => {
    const exact = names.full.includes(query);
    const phrase = !exact && names.full.some((name) => name.includes(query));
    const hits = weights.filter(Boolean).length;
    const score = (phrase ? 20 : 0) + weights.reduce((sum, weight) => sum + weight, 0) * hits;
    if (exact || score) results.push({ item, exact, score, hits });
  };
  for (const [key, { names, hints, related, category }] of index.tags) {
    const weights = words.map((word) => Math.max(
      12 * strength(names, word, true), 8 * strength(related, word, true),
      6 * strength(hints, word), 3 * strength(category, word),
    ));
    tags.set(key, weights);
    rank(key, names, weights);
  }
  for (const preset of presets) {
    const names = index.combos.get(preset.builtinKey) || field([preset.name]);
    const notes = field([preset.notes]);
    rank(preset, names, words.map((word, i) => Math.max(
      12 * strength(names, word, true), 7 * strength(notes, word, true),
      ...preset.tags.map((key) => 0.7 * (tags.get(key)?.[i] || 0)),
    )));
  }
  // Once a phrase matches, suppress the long tail of hits on just one
  // generic word (e.g. "letters"). Keep partial results for vague requests.
  const best = Math.max(0, ...results.map(({ hits }) => hits));
  return results.filter(({ hits, exact }) => exact || hits >= Math.ceil(best * 0.7))
    .sort((a, b) => Number(b.exact) - Number(a.exact) || b.score - a.score).map(({ item }) => item);
}
