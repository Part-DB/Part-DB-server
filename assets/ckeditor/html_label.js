import {ClassicEditor} from 'ckeditor5'
import {Alignment} from 'ckeditor5';
import {Autoformat} from 'ckeditor5';
import {Base64UploadAdapter} from 'ckeditor5';
import {BlockQuote} from 'ckeditor5';
import {Bold} from 'ckeditor5';
import {Code} from 'ckeditor5';
import {CodeBlock} from 'ckeditor5';
import {Essentials} from 'ckeditor5';
import {FindAndReplace} from 'ckeditor5';
import {FontBackgroundColor} from 'ckeditor5';
import {FontColor} from 'ckeditor5';
import {FontFamily} from 'ckeditor5';
import {FontSize} from 'ckeditor5';
import {GeneralHtmlSupport} from 'ckeditor5';
import {Heading} from 'ckeditor5';
import {Highlight} from 'ckeditor5';
import {HorizontalLine} from 'ckeditor5';
import {HtmlComment} from 'ckeditor5';
import {HtmlEmbed} from 'ckeditor5';
import {Image} from 'ckeditor5';
import {ImageResize} from 'ckeditor5';
import {ImageStyle} from 'ckeditor5';
import {ImageToolbar} from 'ckeditor5';
import {ImageUpload} from 'ckeditor5';
import {Indent} from 'ckeditor5';
import {IndentBlock} from 'ckeditor5';
import {Italic} from 'ckeditor5';
import {Link} from 'ckeditor5';
import {LinkImage} from 'ckeditor5';
import {List} from 'ckeditor5';
import {ListProperties} from 'ckeditor5';
import {MediaEmbed} from 'ckeditor5';
import {Paragraph} from 'ckeditor5';
import {PasteFromOffice} from 'ckeditor5';
import {RemoveFormat} from 'ckeditor5';
import {SourceEditing} from 'ckeditor5';
import {SpecialCharacters} from 'ckeditor5';
import {SpecialCharactersArrows} from 'ckeditor5';
import {SpecialCharactersCurrency} from 'ckeditor5';
import {SpecialCharactersEssentials} from 'ckeditor5';
import {SpecialCharactersLatin} from 'ckeditor5';
import {SpecialCharactersMathematical} from 'ckeditor5';
import {SpecialCharactersText} from 'ckeditor5';
import {Strikethrough} from 'ckeditor5';
import {Subscript} from 'ckeditor5';
import {Superscript} from 'ckeditor5';
import {Table} from 'ckeditor5';
import {TableCaption} from 'ckeditor5';
import {TableCellProperties} from 'ckeditor5';
import {TableColumnResize} from 'ckeditor5';
import {TableProperties} from 'ckeditor5';
import {TableToolbar} from 'ckeditor5';
import {Underline} from 'ckeditor5';
import {WordCount} from 'ckeditor5';
import PartDBLabel from "./plugins/PartDBLabel/PartDBLabel";
import {sanitizeLabelHtml} from "./plugins/PartDBLabel/PartDBLabelHtmlEmbed";
import SpecialCharactersGreek from "./plugins/special_characters_emoji";

class Editor extends ClassicEditor {}

// Plugins to include in the build.
Editor.builtinPlugins = [
    Alignment,
    Autoformat,
    Base64UploadAdapter,
    BlockQuote,
    Bold,
    Code,
    CodeBlock,
    Essentials,
    FindAndReplace,
    FontBackgroundColor,
    FontColor,
    FontFamily,
    FontSize,
    GeneralHtmlSupport,
    Heading,
    Highlight,
    HorizontalLine,
    HtmlComment,
    HtmlEmbed,
    Image,
    ImageResize,
    ImageStyle,
    ImageToolbar,
    ImageUpload,
    Indent,
    IndentBlock,
    Italic,
    Link,
    LinkImage,
    List,
    ListProperties,
    MediaEmbed,
    Paragraph,
    PasteFromOffice,
    RemoveFormat,
    SourceEditing,
    SpecialCharacters,
    SpecialCharactersArrows,
    SpecialCharactersCurrency,
    SpecialCharactersEssentials,
    SpecialCharactersLatin,
    SpecialCharactersMathematical,
    SpecialCharactersText,
    Strikethrough,
    Subscript,
    Superscript,
    Table,
    TableCaption,
    TableCellProperties,
    TableColumnResize,
    TableProperties,
    TableToolbar,
    Underline,
    WordCount,

    PartDBLabel,
    SpecialCharactersGreek
];

/**
 * dompdf can not parse hsl() colors, which CKEditor uses by default (in its color palettes and color pickers). So all
 * colors of the label editor use rgb() instead: The default CKEditor palette, converted to rgb.
 */
const LABEL_COLORS = [
    {color: 'rgb(0, 0, 0)', label: 'Black'},
    {color: 'rgb(77, 77, 77)', label: 'Dim grey'},
    {color: 'rgb(153, 153, 153)', label: 'Grey'},
    {color: 'rgb(230, 230, 230)', label: 'Light grey'},
    {color: 'rgb(255, 255, 255)', label: 'White', hasBorder: true},
    {color: 'rgb(230, 77, 77)', label: 'Red'},
    {color: 'rgb(230, 153, 77)', label: 'Orange'},
    {color: 'rgb(230, 230, 77)', label: 'Yellow'},
    {color: 'rgb(153, 230, 77)', label: 'Light green'},
    {color: 'rgb(77, 230, 77)', label: 'Green'},
    {color: 'rgb(77, 230, 153)', label: 'Aquamarine'},
    {color: 'rgb(77, 230, 230)', label: 'Turquoise'},
    {color: 'rgb(77, 153, 230)', label: 'Light blue'},
    {color: 'rgb(77, 77, 230)', label: 'Blue'},
    {color: 'rgb(153, 77, 230)', label: 'Purple'},
];

/** The color picker (custom colors) must output rgb() too */
const LABEL_COLOR_PICKER = {format: 'rgb'};

// Editor configuration.
Editor.defaultConfig = {
    toolbar: {
        items: [
            'heading',
            'alignment',
            '|',
            'bold',
            'italic',
            'underline',
            'strikethrough',
            'subscript',
            'superscript',
            'removeFormat',
            'highlight',
            '|',
            'fontBackgroundColor',
            'fontColor',
            'fontSize',
            '|',
            'fontFamily',
            'link',
            'bulletedList',
            'numberedList',
            'outdent',
            'indent',
            '|',
            'specialCharacters',
            'horizontalLine',
            '|',
            'imageUpload',
            'blockQuote',
            'insertTable',
            'mediaEmbed',
            'code',
            'codeBlock',
            'htmlEmbed',
            '|',
            'undo',
            'redo',
            'findAndReplace',
            'sourceEditing',
            '|',
            'partdb_label',
            'partdb_barcode',
            'partdb_part_image',
        ],
        shouldNotGroupWhenFull: true
    },
    language: 'en',
    fontColor: {
        colors: LABEL_COLORS,
        colorPicker: LABEL_COLOR_PICKER,
    },
    fontBackgroundColor: {
        colors: LABEL_COLORS,
        colorPicker: LABEL_COLOR_PICKER,
    },
    fontFamily: {
        options: [
            'default',
            'DejaVu Sans Mono, monospace',
            'DejaVu Sans, sans-serif',
            'DejaVu Serif, serif',
            'Helvetica, Arial, sans-serif',
            'Times New Roman, Times, serif',
            'Courier New, Courier, monospace',
            'Unifont, monospace',
        ],
        supportAllValues: true
    },
    'fontSize': {
        options: [
            'default',
            6,
            7,
            8,
            9,
            10,
            11,
            12,
            13,
            14,
            15,
            16,
            17,
            18,
            19,
            20,
            21,
        ],
        supportAllValues: true
    },
    // Allow all HTML features for our labels
    htmlSupport: {
        allow: [
            {
                name: /.*/,
                attributes: true,
                classes: true,
                styles: true
            }
        ],
        disallow: [
            //Some rudimentary protection against XSS, even if it is not really needed as this is only parsed by DOMHTML which does not support any kind of script execution.
            {
                name: /^(head|body|html|script)$/i,
            },
            {
                name: /.*/,
                attributes: /^on.*/i
            },
            //The content is rendered inside our page, and label profiles may be edited by other users. So it must not be able to start
            //our Stimulus controllers via data attributes, or to add forms and fields to the page. Neither has a use on a label.
            {
                name: /.*/,
                attributes: /^data-.*/i
            },
            {
                name: /^(form|fieldset|input|button|select|textarea|iframe|object|embed)$/i,
            }
        ]
    },
    image: {
        toolbar: [
            'imageTextAlternative',
            'imageStyle:inline',
            'imageStyle:wrapText',
            //Like the default "imageStyle:breakText" dropdown, but with the "alignCenter" style instead of the default "block"
            //style: The block style has no CSS class, so that centered images could not be distinguished from images of
            //existing labels, which are not centered on the label (see label_style.css.twig)
            {
                name: 'imageStyle:breakTextCentered',
                title: 'Break text',
                items: ['imageStyle:alignBlockLeft', 'imageStyle:alignCenter', 'imageStyle:alignBlockRight'],
                defaultItem: 'imageStyle:alignCenter',
            },
            'linkImage',
            'partdb_image_size',
        ],
        styles: {
            options: ['inline', 'alignLeft', 'alignRight', 'alignCenter', 'alignBlockLeft', 'alignBlockRight', 'block', 'side'],
        },
        //Percentages would be relative to the (much wider) editor, and not to the label, so use absolute sizes instead
        resizeUnit: 'px',
        //New images are block images, which get the "Wrap text: left" style (see PartDBLabelImageStyles)
        insert: {
            type: 'block',
        },
    },
    //Show HTML snippets rendered (like on the label), their source is edited in a dialog (see PartDBLabelHtmlEmbed.js)
    htmlEmbed: {
        showPreviews: true,
        sanitizeHtml: sanitizeLabelHtml,
    },
    table: {
        contentToolbar: [
            'tableColumn',
            'tableRow',
            'mergeTableCells',
            'tableCellProperties',
            'tableProperties'
        ],
        tableProperties: {
            borderColors: LABEL_COLORS,
            backgroundColors: LABEL_COLORS,
            colorPicker: LABEL_COLOR_PICKER,
        },
        tableCellProperties: {
            borderColors: LABEL_COLORS,
            backgroundColors: LABEL_COLORS,
            colorPicker: LABEL_COLOR_PICKER,
        },
    },
};

export default { Editor };
