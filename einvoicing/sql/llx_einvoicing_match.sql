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

-- What a user matched once on a received invoice, found again by the next ones: the product of a line
-- of a vendor, by the GTIN or the label of the line, and the vendor of an invoice carrying no SIREN nor
-- VAT number, by its electronic address. The vendor reference of a line is remembered as a buying price
-- of the vendor (llx_product_fournisseur_price), as the module always did, not here.
CREATE TABLE llx_einvoicing_match (
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	fk_soc integer DEFAULT 0 NOT NULL,			-- Vendor the match holds for, 0 for the match of a vendor
	object_type varchar(16) NOT NULL,			-- What is found: 'product', 'thirdparty' or 'buyprice' (a buying price of the vendor)
	match_type varchar(16) NOT NULL,			-- What it is found by: 'gtin', 'label' (label and unit of the line), 'address' (electronic address of the vendor), 'vendorref' (reference the vendor writes on its invoices)
	match_key varchar(255) NOT NULL,			-- The key, normalized
	fk_object integer NOT NULL,					-- The product, the thirdparty or the buying price found
	label varchar(255),							-- What the key was made from, as the invoice wrote it
	date_creation datetime NOT NULL,
	tms timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	fk_user_creat integer
) ENGINE = innodb;
