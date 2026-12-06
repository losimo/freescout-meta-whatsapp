<?php

namespace Modules\MetaWhatsApp\Support;

/**
 * The name of one template field, written once for the picker and for the
 * refusal above it, so the message names the field the agent can see on the
 * page (#92). The picker passes the button text; the signed shape carries no
 * button text, so the refusal passes no text and a button is "the link".
 */
class TemplateFieldLabel
{
    /**
     * @param array       $field      a field of the described or signed shape: slot, key
     * @param string      $format     'named' or 'positional'
     * @param string|null $buttonText the button's text when the caller has it
     */
    public static function for(array $field, string $format, ?string $buttonText = null): string
    {
        if ($field['slot'] === 'header') {
            return __('metawhatsapp::metawhatsapp.template_field_header');
        }
        if ($field['slot'] === 'button') {
            return $buttonText === null
                ? __('metawhatsapp::metawhatsapp.template_field_link')
                : __('metawhatsapp::metawhatsapp.template_field_button', ['text' => $buttonText]);
        }
        if ($format === 'named') {
            return (string) $field['key'];
        }

        return __('metawhatsapp::metawhatsapp.template_variable_label', ['n' => $field['key']]);
    }
}
