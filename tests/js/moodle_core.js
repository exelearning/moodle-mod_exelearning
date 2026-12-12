// Minimal substitutes for the Moodle AMD dependencies of editor_modal.
export const get_string = async (key, component, detail) => detail || key;
export default {debug() {}, error() {}};
