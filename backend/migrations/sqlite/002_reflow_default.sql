-- "Remove excess line breaks" is now on by default. Prefs used to be stored in full, so drop the
-- stored value to let existing users pick up the new default.
UPDATE users SET prefs = json_remove(prefs, '$.reflow') WHERE prefs IS NOT NULL AND json_valid(prefs);
