-- Copyright (C) 2026		John BOTELLA
--
-- This program is free software: you can redistribute it and/or modify
-- it under the terms of the GNU General Public License as published by
-- the Free Software Foundation, either version 3 of the License, or
-- (at your option) any later version.
--
-- This program is distributed in the hope that it will be useful,
-- but WITHOUT ANY WARRANTY; without even the implied warranty of
-- MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
-- GNU General Public License for more details.
--
-- You should have received a copy of the GNU General Public License
-- along with this program.  If not, see https://www.gnu.org/licenses/.

-- One match per key: the import reads the table by vendor, type and key
ALTER TABLE llx_einvoicing_match ADD UNIQUE INDEX uk_einvoicing_match (entity, fk_soc, object_type, match_type, match_key);
-- The list of the matches of a product or a thirdparty
ALTER TABLE llx_einvoicing_match ADD INDEX idx_einvoicing_match_object (object_type, fk_object);
