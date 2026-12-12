// Minimal substitutes for the Moodle AMD dependencies of editor_modal.
// A test holds translations back by setting strings.pending to a promise.
export const strings = {pending: null};
// The strings whose text a test checks, as lang/en/exelearning.php has them.
const TEXTS = {editorsavefailed: 'The package could not be saved: {$a}'};
export const get_string = async (key, component, detail) => {
    if (strings.pending) {
        await strings.pending;
    }
    if (TEXTS[key]) {
        return TEXTS[key].replace('{$a}', detail);
    }
    return detail || key;
};
export default {debug() {}, error() {}};
