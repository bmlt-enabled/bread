<?php
if (! defined('ABSPATH')) {
    exit;
}
use Mpdf\Mpdf;
use function DeepCopy\deep_copy;

/**
 * Writes the contents of the meeting list as PDF.
 *
 * @link  https://bmltproject.org
 * @since 2.8.0
 *
 * @package    Bread
 * @subpackage Bread/public
 * @author     bmlt-enabled <help@bmlt.app>
 */
class Bread_ContentGenerator
{
    /**
     * Converts HTML to PDF.
     *
     * @var Mpdf
     */
    private Mpdf $mpdf;
    /**
     * The configuration of the meeting list.
     *
     * @var array
     */
    private array $options;
    private Bread $bread;
    /**
     * The meetings in the meeting list.
     *
     * @var array
     */
    private array $result_meetings;
    /**
     * The standard shortcodes, not including fields in the array representing the meeting.  Used on front and custom sections.
     *
     * @var array
     */
    private array $shortcodes;
    private int $meeting_count;
    private $target_timezone;
    /**
     * Convenient API for dealing with formats.
     *
     * @var Bread_FormatsManager
     */
    private Bread_FormatsManager $formatsManager;
    /**
     * Helper class that enriches the meeting with calculated values.
     *
     * @var Bread_Meeting_Enhancer
     */
    private Bread_Meeting_Enhancer $meetingEnhancer;
    /**
     * Usually, the key fieled in the array representing the meeting is used to insert a value into a template.  But we also have these convenience names.
     *
     * @var array
     */
    private array $legacy_synonyms = array(
        'borough'   => 'location_city_subsection',
        'time'      => 'start_time',
        'state'     => 'location_province',
        'street'    => 'location_street',
        'neighborhood'  => 'location_neighborhood',
        'city'          => 'location_municipality',
        'zip'           => 'location_postal_code_1',
        'location'      => 'location_text',
        'info'          => 'location_info',
        'county'        => 'location_sub_province',
        'group'         => 'meeting_name',
        'email'         => 'email_contact',
        'mins'          => 'duration_m',
        'hrs'           => 'duration_h',
        "area"          => 'area_name',
    );
    /**
     * Simple clean up the output
     *
     * @var array
     */
    private array $clean_up;
    /**
     * Regular expressions for clean up the output
     *
     * @var array
     */
    private array $preg_clean_up = array(
        '/<[a-z]+\s*>[\s,]*<\/[^>]*>/i' => '',
        '/\s\s+/i' => ' ',
        '/\([\s,]*\)\s*/i' => '',
        '/(<\/?p>|<br \/>|<td [^>]*>|\))\s*,/i' => '\1',
        '/,\s*(,| \(|<\/?p|<br|<\/td>|<\/span><\/td>)/i' => '\1',
        '/<p>\s*/i' => '<p>',
    );
    /**
     * The constuctor sets things up so that we are ready to generate.
     *
     * @param Mpdf $mpdf The object that converts HTML to PDF.
     * @param Bread $bread The configuration of the meeting list.
     * @param array $result_meetings The meetings to be included in the list.
     * @param Bread_FormatsManager $formatsManager
     */
    function __construct(Mpdf $mpdf, Bread $bread, array $result_meetings, Bread_FormatsManager $formatsManager)
    {
        $this->mpdf = $mpdf;
        $this->bread = $bread;
        $this->options = $bread->getOptions();
        $this->result_meetings = $this->orderByWeekdayStart($result_meetings);
        $this->formatsManager = $formatsManager;
        if (isset($_GET['time_zone'])) {
            $this->target_timezone = timezone_open($_GET['time_zone']);
        }
        $this->meeting_count = count($this->result_meetings);
        $this->shortcodes = array(
            '<h2>'                          => '<h2 style="font-size:' . $this->options['front_page_font_size'] . 'pt!important;">',
            '<div>[page_break]</div>'       =>  '<pagebreak />',
            '<p>[page_break]</p>'           =>  '<pagebreak />',
            '[page_break]'                  =>  '<pagebreak />',
            '<!--nextpage-->'               =>  '<pagebreak />',
            "[area]"                        =>  (count($this->options['service_bodies']) > 0) ? explode(',', strtoupper($this->options['service_bodies'][0]))[0] : 'Not Used',
            '<div>[new_column]</div>'       =>  '<columnbreak />',
            '<p>[new_column]</p>'           =>  '<columnbreak />',
            '[new_column]'                  =>  '<columnbreak />',
            '[page_break no_page_number]'   => '<pagebreak /><sethtmlpagefooter name="" value="0" />',
            '[start_page_numbers]'          => '<sethtmlpagefooter name="MyFooter" page="ALL" value="1" />',
            "[month_lower]"                 => gmdate("F"),
            "[month_upper]"                 => strtoupper(gmdate("F")),
            "[month]"                       => strtoupper(gmdate("F")),
            "[day]"                         => strtoupper(gmdate("j")),
            "[year]"                        => strtoupper(gmdate("Y")),

        );
        $this->addServiceBodyShortcodes();
        $this->addCityListShortcodes();
        $this->shortcodes = apply_filters("Bread_Section_Shortcodes", $this->shortcodes, $this->bread->bmlt()->get_service_bodies(), $formatsManager->getFormatsUsed());
        if ($this->options['page_fold'] == 'half' || $this->options['page_fold'] == 'full') {
            @$this->mpdf->DefHTMLFooterByName('MyFooter', '<div style="text-align:center;font-size:' . $this->options['pagenumbering_font_size'] . 'pt;font-style: italic;">' . $this->options['nonmeeting_footer'] . '</div>');
            @$this->mpdf->DefHTMLFooterByName('_default', '<div style="text-align:center;font-size:' . $this->options['pagenumbering_font_size'] . 'pt;font-style: italic;">' . $this->options['nonmeeting_footer'] . '</div>');
            @$this->mpdf->DefHTMLFooterByName('Meeting1Footer', '<div style="text-align:center;font-size:' . $this->options['pagenumbering_font_size'] . 'pt;font-style: italic;">' . $this->options['meeting1_footer'] . '</div>');
            @$this->mpdf->DefHTMLFooterByName('Meeting2Footer', '<div style="text-align:center;font-size:' . $this->options['pagenumbering_font_size'] . 'pt;font-style: italic;">' . $this->options['meeting2_footer'] . '</div>');
        }
        if (!empty($this->options['pageheader_content'])) {
            $data = $this->standard_shortcode_replacement('pageheader');
            $header_style = "vertical-align: top; text-align: center; font-weight: bold;margin-top:3px;margin-bottom:3px;";
            $header_style .= "color:" . $this->options['pageheader_textcolor'] . ";";
            $header_style .= "background-color:" . $this->options['pageheader_backgroundcolor'] . ";";
            $header_style .= "font-size:" . $this->options['pageheader_fontsize'] . "pt;";
            $header_style .= "line-height:" . $this->options['content_line_height'] . ";";

            $this->mpdf->SetHTMLHeader(
                '<div style="' . $header_style . '">' . $data . '</div>',
                'O'
            );
        }
        if (!empty($this->options['watermark'])) {
            $this->mpdf->SetWatermarkImage($this->options['watermark'], 0.2, 'F');
            $this->mpdf->showWatermarkImage = true;
        }
        $this->clean_up = array(
            // TineMCE sometimes inserts non-breaking spaces.
            chr(194) . chr(160) => ' ',
            // This line_break stuff seems to be some legacy mechanism
            '<br/>'         => 'line_break',
            '<br />'        => 'line_break',
            'line_break line_break' => '<br />',
            'line_breakline_break'  => '<br />',
            'line_break'    => '<br />',
        );
    }
    /**
     * Adds [service_body_N] (upper case), [service_body_N_name], [service_body_N_description] and [service_body_N_helpline].
     */
    private function addServiceBodyShortcodes(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $name = 'Not Used';
            $description = 'Not Used';
            $helpline = 'Not Used';
            if (isset($this->options['service_bodies'][$i])) {
                $service_body = $this->bread->bmlt()->get_service_body($this->options['service_bodies'][$i]);
                $description = $service_body['description'] ?? 'Not Found';
                $name = $service_body['name'] ?? 'Not Found';
                $helpline = $service_body['helpline'] ?? 'Not Found';
                $url = $service_body['url'] ?? 'Not Found';
            }
            $n = $i + 1;
            $this->shortcodes["[service_body_$n]"] = $name == 'Not Used' ? $name : mb_strtoupper($name, 'UTF-8');
            $this->shortcodes["[service_body_{$n}_name]"] = $name;
            $this->shortcodes["[service_body_{$n}_description]"] = $description;
            $this->shortcodes["[service_body_{$n}_helpline]"] = $helpline;
            $this->shortcodes["[service_body_{$n}_url]"] = $url;
        }
        $this->shortcodes['[service_body]'] = $this->shortcodes['[service_body_1]'];
        $this->shortcodes['[service_body_name]'] = $this->shortcodes['[service_body_1_name]'];
        $this->shortcodes['[service_body_description]'] = $this->shortcodes['[service_body_1_description]'];
        $this->shortcodes['[service_body_helpline]'] = $this->shortcodes['[service_body_1_helpline]'];
        $this->shortcodes['[service_body_url]'] = $this->shortcodes['[service_body_1_url]'];
    }
    /**
     * Adds [city_list] (comma separated), [city_list_upper] (comma separated, upper case)
     * and [city_list_lines] (one city per line): the distinct cities of the meetings on the list,
     * in alphabetical order for the language of the meeting list.  Cities that differ only in
     * upper/lower case are listed once, and meetings without a city are skipped.
     */
    private function addCityListShortcodes(): void
    {
        $cities = array();
        foreach ($this->result_meetings as $meeting) {
            $city = trim($this->get_field($meeting, 'location_municipality'));
            if ($city === '') {
                continue;
            }
            $key = mb_strtolower($city, 'UTF-8');
            if (!isset($cities[$key])) {
                $cities[$key] = $city;
            }
        }
        $cities = array_values($cities);
        $locale = $this->bread->getTranslateTable()[$this->options['weekday_language']]['LOCALE'] ?? 'en_US';
        $collator = class_exists('Collator') ? collator_create($locale) : null;
        if ($collator) {
            $collator->setAttribute(Collator::NUMERIC_COLLATION, Collator::ON);
            $collator->sort($cities);
        } else {
            usort($cities, 'strnatcasecmp');
        }
        $escape = fn(string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        $this->shortcodes['[city_list]'] = $escape(implode(', ', $cities));
        $this->shortcodes['[city_list_upper]'] = $escape(mb_strtoupper(implode(', ', $cities), 'UTF-8'));
        $this->shortcodes['[city_list_lines]'] = implode('<br />', array_map($escape, $cities));
    }
    /**
     * Generates the contents of the meeting list.
     *
     * @param int $num_columns The number of columns in the meeting list.
     * @return void
     */
    public function generate(int $num_columns): void
    {
        require_once __DIR__ . '/class-bread-meetingslist-structure.php';
        require_once __DIR__ . '/class-bread-meeting-enhancer.php';
        $this->mpdf->SetColumns($num_columns, '', $this->options['column_gap']);
        if ($this->options['page_fold'] == 'half' || $this->options['page_fold'] == 'full') {
            $this->write_front_page();
            if ($this->options['booklet_columns'] > 1) {
                $this->mpdf->SetColumns($this->options['booklet_columns'], '', $this->options['column_gap']);
            }
        }
        $this->mpdf->WriteHTML('td{font-size: ' . $this->options['content_font_size'] . "pt;line-height:" . $this->options['content_line_height'] . ';}', 1);
        $this->mpdf->SetDefaultBodyCSS('font-size', $this->options['content_font_size'] . 'pt');
        $this->mpdf->SetDefaultBodyCSS('line-height', $this->options['content_line_height']);
        $lang = $this->options['weekday_language'];
        if ($lang == 'fa') {
            $this->mpdf->SetDefaultBodyCSS('direction', 'rtl');
        }
        if ($this->options['page_fold'] == 'half' || $this->options['page_fold'] == 'full') {
            $this->WriteHTML('<sethtmlpagefooter name="Meeting1Footer" page="ALL" />');
        }
        $this->meetingEnhancer = new Bread_Meeting_Enhancer($this->bread);
        foreach ($this->result_meetings as &$value) {
            $value = $this->meetingEnhancer->enhance_meeting($value, $lang, $this->formatsManager);
        }
        $meetingslistStructure = new Bread_Meetingslist_Structure($this->bread, $this->result_meetings, $lang, $this->options['include_additional_list'] ? 0 : -1);
        $this->writeMeetings($this->options['meeting_template_content'], $meetingslistStructure);

        if ($this->options['page_fold'] !== 'half' && $this->options['page_fold'] !== 'full') {
            $this->write_custom_section();
            $this->write_front_page();
        } else {
            $this->mpdf->WriteHTML('<sethtmlpagefooter name="MyFooter" page="ALL" />');
            $this->write_custom_section();
        }
    }
    /**
     * Writes a HTML string to th PDF.
     *
     * @param string $str The string to be written.
     * @return void
     */
    private function writeHTML(string $str): void
    {
        //$str = htmlentities($str);
        @$this->mpdf->WriteHTML(wpautop(stripslashes($str)));
    }
    /**
     * Replace the shortcodes with the standard values (not meeting dependent).
     *
     * @param string $page The text containing the shortcodes.
     * @return string
     */
    private function standard_shortcode_replacement(string $page): string
    {
        $search_strings = array();
        $replacements = array();
        foreach ($this->shortcodes as $key => $value) {
            $search_strings[] = $key;
            $replacements[] = $value;
        }

        $search_strings[] = '[meeting_count]';
        $replacements[] =  $this->meeting_count;
        $data = $this->options[$page . '_content'];
        $data = $this->locale_month_replacement($data, 'lower');
        $data = $this->locale_month_replacement($data, 'upper');
        $data = str_replace($search_strings, $replacements, $data);
        $this->replace_format_shortcodes($data, $page);
        $data = str_replace("[date]", strtoupper(gmdate("F Y")), $data);
        if ($this->target_timezone) {
            $data = str_replace('[timezone]', $this->target_timezone->getName(), $data);
        }
        $qr_pos = strpos($data, "[QRCode");
        if ($qr_pos) {
            $qr_end = strpos($data, ']', $qr_pos);
            $data = substr($data, 0, $qr_pos) .
                '<barcode type="QR" disableborder="1" ' .
                substr($data, $qr_pos + 8, $qr_end - $qr_pos - 8) .
                '/>' .
                substr($data, $qr_end + 1);
        }
        return $data;
    }
    /**
     * Replace [month] shortcodes with the locale-specific name of the month.
     *
     * @param string $data The text containing the shortcode.
     * @param string $case 'upper' or 'lower'
     * @return string The text with the shortcode replaced by the value.
     */
    private function locale_month_replacement(string $data, string $case): string
    {
        $strpos = strpos($data, "[month_$case" . "_");
        if ($strpos !== false) {
            $locLang = substr($data, $strpos + 13, 2);
            if (!isset($this->bread->getTranslateTable()[$locLang])) {
                $locLang = 'en';
            }
            $fmt = new IntlDateFormatter(
                $this->bread->getTranslateTable()[$locLang]['LOCALE'],
                IntlDateFormatter::FULL,
                IntlDateFormatter::FULL
            );
            $fmt->setPattern('LLLL');
            $month = $fmt->format(time());
            if ($case == 'upper') {
                $month = mb_strtoupper($month, 'UTF-8');
            }
            return substr_replace($data, $month, $strpos, 16);
        }
        return $data;
    }
    /**
     * Order the meetings  so that the list starts on the day of the week selected in the configuation.
     *
     * @param array $result_meetings The meetings
     * @return array The meetings.
     */
    private function orderByWeekdayStart(array &$result_meetings): array
    {
        $days = array_column($result_meetings, 'weekday_tinyint');
        $today_str = $this->options['weekday_start'];
        return array_merge(
            array_splice($result_meetings, array_search($today_str, $days)),
            array_splice($result_meetings, 0)
        );
    }
    /**
     * Generate the front page.
     *
     * @return void
     */
    private function write_front_page()
    {
        $this->mpdf->WriteHTML('td{font-size: ' . $this->options['front_page_font_size'] . "pt;line-height:" . $this->options['front_page_line_height'] . ';}', 1);
        $this->mpdf->SetDefaultBodyCSS('line-height', $this->options['front_page_line_height']);
        $this->mpdf->SetDefaultBodyCSS('font-size', $this->options['front_page_font_size'] . 'pt');
        $this->mpdf->SetDefaultBodyCSS('background-color', '#ffffff00');
        $this->options['front_page_content'] = wp_unslash($this->options['front_page_content']);
        $data = $this->standard_shortcode_replacement('front_page');

        $querystring_custom_items = array();
        preg_match_all('/(\[querystring_custom_\d+\])/', $this->options['front_page_content'], $querystring_custom_items);
        foreach ($querystring_custom_items[0] as $querystring_custom_item) {
            $mod_qs_ci = str_replace("]", "", str_replace("[", "", $querystring_custom_item));
            $data = str_replace($querystring_custom_item, (isset($_GET[$mod_qs_ci]) ? $_GET[$mod_qs_ci] : "NOT SET"), $data);
        }
        $data = $this->wrapCenteredImages($data);
        $this->writeHTMLwithAdditionalMeetinglist($data);
        $this->mpdf->showWatermarkImage = false;
    }
    /**
     * Generate the custom section.
     *
     * @return void
     */
    private function write_custom_section()
    {
        $this->mpdf->SetHTMLHeader();
        if (isset($this->options['pageheader_content']) && trim($this->options['pageheader_content'])) {
            $this->mpdf->SetTopMargin($this->options['margin_header']);
        }
        $this->mpdf->SetDefaultBodyCSS('line-height', $this->options['custom_section_line_height']);
        $this->mpdf->SetDefaultBodyCSS('font-size', $this->options['custom_section_font_size'] . 'pt');
        $this->mpdf->SetDefaultBodyCSS('background-color', '#ffffff00');
        $data = $this->standard_shortcode_replacement('custom_section');
        //$this->mpdf->WriteHTML('td{font-size: ' . $this->options['custom_section_font_size'] . "pt;line-height:" . $this->options['custom_section_line_height'] . ';}', 1);
        $data = $this->wrapCenteredImages($data);
        $this->writeHTMLwithAdditionalMeetinglist($data);
    }
    /**
     * Avoid making a deep copy of the PDF with all meetings when we
     * create the additional list
     *
     * @var MPDF
     */
    private $deepCopy = null;
    private function getDeepCopy($m)
    {
        if ($this->deepCopy === null) {
            $this->deepCopy = deep_copy($m);
        }
        return $this->deepCopy;
    }
    /**
     * Generate the meeting list itself, using the specified template and the meetings as structed by the heading manager.
     *
     * @param string $template
     * @param Bread_Meetingslist_Structure $meetingslistStructure
     * @return void
     */
    private function writeMeetings(string $template, Bread_Meetingslist_Structure $meetingslistStructure): void
    {
        $template = wpautop(stripslashes($template));
        $template = str_replace("&nbsp;", " ", $template);
        $analysedTemplate = $this->analyseTemplate($template);

        /***
         * You might be wondering why I am not using keep-with-table...
         * The problem is, keep with table doesn't work with columns, only pages.
         * We want to check that a header and at least one meeting fits, so we write it
         * to a test PDF, see how big it is, and check if it will fit.
         */
        $test_pages = $this->getDeepCopy($this->mpdf);
        while ($subheadings = $meetingslistStructure->iterateMainHeading()) {
            while ($meetings = $meetingslistStructure->iterateSubHeading($subheadings)) {
                while ($meeting_value = $meetingslistStructure->iterateMeetings($meetings)) {
                    $header = $meetingslistStructure->calculateHeading();
                    $data = $this->write_single_meeting(
                        $meeting_value,
                        $template,
                        $analysedTemplate
                    );
                    $this->writeBreak($test_pages);
                    $y_startpos = $test_pages->y;
                    @$test_pages->WriteHTML($header . $data);
                    $y_diff = $test_pages->y - $y_startpos;
                    if ($y_diff >= $this->mpdf->h - ($this->mpdf->y + $this->mpdf->bMargin + 5) - $this->mpdf->kwt_height) {
                        $this->writeBreak($this->mpdf);
                        if (empty($header)) {
                            $header = $meetingslistStructure->calculateContHeader();
                        }
                    }
                    $this->WriteHTML($header . $data);
                }
            }
        }
    }
    /**
     * Write a break between meetings, so that the meeting does not get broken up in the printout.
     *   In booklets, a page break.  In fliers, a column break.
     *
     * @param Mpdf $mpdf
     * @return void
     */
    private function writeBreak(Mpdf $mpdf)
    {
        if ($this->options['page_fold'] === 'half' || $this->options['page_fold'] === 'full') {
            if ($this->options['booklet_columns'] > 1) {
                $mpdf->WriteHTML("<columnbreak />");
            } else {
                $mpdf->WriteHTML("<pagebreak />");
            }
        } else {
            $mpdf->WriteHTML("<columnbreak />");
        }
    }
    /**
     * Break up the template into chunks, so that it can be efficiently processed/ filled with values from the meeting.
     *
     * @param string $template
     * @return array chunks to be used by the write_single_meeting method.
     */
    private function analyseTemplate(string $template): array
    {
        $arr = preg_split('/\W+/', $template, 0, PREG_SPLIT_OFFSET_CAPTURE);
        $arr = array_reverse($arr, true);
        $ret = array();
        foreach ($arr as $item) {
            if (strlen($item[0]) < 3) {
                continue;
            }
            $htmlTags = array('table', 'tbody', 'strong', 'left', 'right', 'top', 'bottom', 'center', 'align', 'font', 'size', 'text', 'style', 'family', 'vertical', 'color', 'QRCode');
            if (in_array($item[0], $htmlTags)) {
                continue;
            }
            if ($item[1] > 0 && $template[$item[1] - 1] == '['
                && $template[$item[1] + strlen($item[0])] == ']'
            ) {
                $item[0] = '[' . $item[0] . ']';
                $item[1] = $item[1] - 1;
                $item[2] = true;
            } else {
                $item[2] = false;
            }
            $ret[] = $item;
        }
        return $ret;
    }

    /**
     * Write a single meeting to the PDF
     *
     * @param array $meeting_value The meeting data.
     * @param string $template
     * @param array $analysedTemplate
     * @return string
     */
    private function write_single_meeting(array $meeting_value, string $template, array $analysedTemplate): string
    {
        $data = $template;
        $namedValues = array();
        foreach ($meeting_value as $field => $notUsed) {
            $namedValues[$field] = $this->get_field($meeting_value, $field);
        }
        foreach ($this->legacy_synonyms as $syn => $field) {
            $namedValues[$syn] = $namedValues[$field];
        }
        foreach ($analysedTemplate as $item) {
            $name = $item[0];
            if ($item[2]) {
                $name = substr($name, 1, strlen($name) - 2);
            }
            if (isset($namedValues[$name])) {
                $data = substr_replace($data, $namedValues[$name], $item[1], strlen($item[0]));
            }
        }
        $qr_pos = strpos($data, "[QRCode");
        if ($qr_pos) {
            $qr_end = strpos($data, ']', $qr_pos);
            $data = substr($data, 0, $qr_pos) .
                '<barcode type="QR" disableborder="1" ' .
                substr($data, $qr_pos + 8, $qr_end - $qr_pos - 8) .
                '/>' .
                substr($data, $qr_end + 1);
        }
        do {
            $data = preg_replace('/,\s*(,| \(|<p|<br)/i', '\1', $data, -1, $count);
        } while ($count > 0);
        $data = str_replace(array_keys($this->clean_up), array_values($this->clean_up), $data);
        $data = preg_replace(array_keys($this->preg_clean_up), array_values($this->preg_clean_up), $data);

        do {
            $data = preg_replace('/,\s*(,| \(|<p|<br)/i', '\1', $data, -1, $count);
        } while ($count > 0);
        $data = preg_replace('/\s+,/i', ',', $data);
        return $data;
    }
    function wrapCenteredImages(string $html): string
    {
        return preg_replace_callback('~<img\b[^>]*>~i', function ($match) {
            $tag = $match[0];

            if (!preg_match('~\bclass\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))~i', $tag, $classMatch)) {
                return $tag;
            }

            $class = $classMatch[1] ?? $classMatch[2] ?? $classMatch[3] ?? '';
            $classes = preg_split('/\s+/', trim($class));

            return in_array('aligncenter', $classes, true) ? "<div class=\"aligncenter\" style=\"text-align: center;\">{$tag}</div>" : $tag;
        }, $html);
    }
    /**
     * Generate the PDF of templates that also contain "additional lists" and format tables.
     *
     * @param string $data The template.
     * @return void
     */
    private function writeHTMLwithAdditionalMeetinglist(string $data)
    {
        $strs = array(
            '<p>[additional_meetinglist]</p>',
            '[additional_meetinglist]',
            '<p>[service_meetings]</p>',
            '[service_meetings]'
        );

        foreach ($strs as $str) {
            $pos = strpos($data, $str);
            if (!$pos) {
                continue;
            }
            if ($this->options['page_fold'] == 'half' || $this->options['page_fold'] == 'full') {
                $this->WriteHTML('<sethtmlpagefooter name="Meeting2Footer" page="ALL" />');
            }
            $this->WriteHTML(substr($data, 0, $pos));
            $this->write_additional_meetinglist();
            if ($this->options['page_fold'] == 'half' || $this->options['page_fold'] == 'full') {
                $this->WriteHTML('<sethtmlpagefooter name="MyFooter" page="ALL" />');
            }
            $this->WriteHTML(substr($data, $pos + strlen($str)));
            return;
        }
        $this->WriteHTML($data);
    }

    private function replace_format_shortcodes(&$data, $page_name)
    {
        $lang = $this->options['weekday_language'];
        $this->shortcode_formats('[format_codes_used_basic]', false, $lang, false, $page_name, $data);
        $this->shortcode_formats('[format_codes_used_basic_large]', false, $lang, false, $page_name, $data, true);
        $this->shortcode_formats('[format_codes_used_detailed]', true, $lang, false, $page_name, $data);
        $this->shortcode_formats('[format_codes_used_basic_es]', false, 'es', true, $page_name, $data);
        $this->shortcode_formats('[format_codes_used_detailed_es]', true, 'es', true, $page_name, $data);
        $this->shortcode_formats('[format_codes_used_basic_fr]', false, 'fr', true, $page_name, $data);
        $this->shortcode_formats('[format_codes_all_basic]', false, $lang, true, $page_name, $data);
        $this->shortcode_formats('[format_codes_all_basic_large]', false, $lang, true, $page_name, $data, true);
        $this->shortcode_formats('[format_codes_all_detailed]', true, $lang, true, $page_name, $data);
    }
    private function shortcode_formats($shortcode, $detailed, $lang, $isAll, $page, &$str, $large = false)
    {
        $pos = strpos($str, $shortcode);
        if ($pos == false) {
            return;
        }
        $value = '';
        if ($detailed) {
            $value = $this->formatsManager->write_detailed_formats($lang, $isAll, $this->options[$page . '_line_height'], $this->options[$page . '_font_size'] . "pt");
        } else {
            $value = $this->formatsManager->write_formats($lang, $isAll, $this->options[$page . '_line_height'], $this->options[$page . '_font_size'] . "pt", !$large);
        }
        $str = substr($str, 0, $pos) . $value . substr($str, $pos + strlen($shortcode));
    }
    private function get_field(array $obj, string $field): mixed
    {
        $value = '';
        if (isset($obj[$field])) {
            $value = $this->bread->bmlt()->parse_field($obj[$field]);
        }
        return $value;
    }
    function write_additional_meetinglist()
    {
        if (isset($this->options['additional_list_template_content']) && trim($this->options['additional_list_template_content'])) {
            $template = $this->options['additional_list_template_content'];
        } else {
            $template = $this->options['meeting_template_content'];
        }
        if (empty($this->options['additional_list_language'])) {
            $this->options['additional_list_language'] = $this->options['weekday_language'];
        }
        $additional_list_query = false;
        $additional_meetinglist_result = $this->result_meetings;
        /**
         * If we are selecting the meetings in the second list based on some format, we don't need another BMLT query.
         */
        if (empty($this->options['additional_list_format_key'])) {
            $additional_meetinglist_result = $this->bread->bmlt()->doAdditionalListQuery();
            $this->adjust_timezone($additional_meetinglist_result, $this->target_timezone);
        }
        if ($additional_list_query || $this->options['weekday_language'] != $this->options['additional_list_language']) {
            foreach ($additional_meetinglist_result as &$value) {
                $value = $this->meetingEnhancer->enhance_meeting($value, $this->options['additional_list_language'], $this->formatsManager, $additional_list_query);
            }
        }
        $meetingslistStructure = new Bread_Meetingslist_Structure($this->bread, $additional_meetinglist_result, $this->options['additional_list_language'], 1);
        $this->writeMeetings($template, $meetingslistStructure);
        return;
    }

    private function adjust_timezone(&$meetings, $target_timezone)
    {
        if (!$target_timezone) {
            return;
        }
        $target_midnight = new DateTime();
        $target_midnight->setTimezone($target_timezone);
        $target_midnight->setTime(23, 59);
        $target_yesterday = new DateTime();
        $target_yesterday->setTimezone($target_timezone);
        $target_yesterday->setTime(0, 0);
        foreach ($meetings as &$meeting) {
            if (!empty($meeting['time_zone'])) {
                $meeting_time_zone = timezone_open($meeting['time_zone']);
                if ($meeting_time_zone) {
                    $date = date_create($meeting['start_time'], $meeting_time_zone);
                    date_timezone_set($date, $target_timezone);
                    $meeting['start_time'] = $date->format('H:i');
                    if ($date >= $target_midnight) {
                        $meeting['weekday_tinyint'] = $meeting['weekday_tinyint'] + 1;
                        if ($meeting['weekday_tinyint'] == 8) {
                            $meeting['weekday_tinyint'] = 1;
                        }
                    } elseif ($date < $target_yesterday) {
                        $meeting['weekday_tinyint'] = $meeting['weekday_tinyint'] - 1;
                        if ($meeting['weekday_tinyint'] == 0) {
                            $meeting['weekday_tinyint'] = 7;
                        }
                    }
                }
            }
        }
        usort($meetings, array($this, "sortDayTime"));
    }
}
