// Minimal substitutes for the Moodle AMD dependencies of editor_modal.
// A test holds translations back by setting strings.pending to a promise.
export const strings = {pending: null};
export const get_string = async (key, component, detail) => {
    if (strings.pending) {
        await strings.pending;
    }
    return detail || key;
};
export default {debug() {}, error() {}};
